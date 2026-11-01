<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Application\Services\TranscriptionAiGenerator;
use Ai\Application\Services\TranscriptionContentContextBuilder;
use Ai\Application\Services\TranscriptionFolderMemoryPrompt;
use Ai\Application\Services\TranscriptionWorkFolderAccessService;
use Ai\Application\Services\TranscriptionWorkFolderMemoryItemFactory;
use Ai\Application\Services\TranscriptionWorkFolderMemoryService;
use Ai\Application\Services\TranscriptionWorkFolderMemoryWriter;
use Ai\Application\Services\WorkspaceCreditRecorder;
use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Transcription;
use Billing\Domain\ValueObjects\CreditCount;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Generator;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Library\CreateTranscriptionWorkFolderMemoryRequestHandler;
use Presentation\Validation\Validator;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryWorkFolderItemRepository;
use Tests\Support\InMemoryWorkFolderRepository;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

final class TranscriptionWorkFolderMemoryApiTest extends TestCase
{
    public function testCreatesFolderMemorySummaryFromTranscription(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription($workspace, $user);
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Site web', $user);
        $folders = (new InMemoryWorkFolderRepository())->add($folder);
        $items = new InMemoryWorkFolderItemRepository();

        $handler = $this->handler(
            $transcription,
            $folders,
            $items,
            completionText: "# Synthese\n\nLe client veut avancer sur le site.",
            eventCalls: 1
        );

        $response = $handler->handle(
            $this->request($workspace, $user, $transcription)->withParsedBody([
                'work_folder_id' => (string) $folder->getId(),
                'title' => 'Synthese appel site',
            ])
        );
        $payload = $this->payload($response);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('work_folder_item', $payload['object']);
        self::assertSame('note', $payload['type']);
        self::assertSame('Synthese appel site', $payload['title']);
        self::assertSame("Synthese\n\nLe client veut avancer sur le site.", $payload['body']);
        self::assertSame('transcription', $payload['metadata']['source_type']);
        self::assertSame((string) $transcription->getId(), $payload['metadata']['source_transcription_id']);
        self::assertSame('transcriber', $payload['metadata']['tool']);
        self::assertSame('folder_memory', $payload['metadata']['summary_kind']);
        self::assertTrue($payload['metadata']['generated_by_ai']);
        self::assertSame(1, $items->count());
    }

    public function testRejectsFolderFromAnotherWorkspace(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [$otherUser, $otherWorkspace] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription($workspace, $user);
        $folder = new WorkFolderEntity($otherWorkspace, WorkFolderType::PROJECT, 'Other project', $otherUser);
        $folders = (new InMemoryWorkFolderRepository())->add($folder);
        $items = new InMemoryWorkFolderItemRepository();

        $handler = $this->handler(
            $transcription,
            $folders,
            $items,
            completionText: 'unused',
            completionCalls: 0
        );

        $this->expectException(NotFoundException::class);

        $handler->handle(
            $this->request($workspace, $user, $transcription)->withParsedBody([
                'work_folder_id' => (string) $folder->getId(),
            ])
        );
    }

    public function testFolderMemoryPromptIncludesLiveCaptureNotesAndMarkers(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription(
            $workspace,
            $user,
            text: 'Alice confirmed the launch checklist should be reviewed Friday.'
        );
        $transcription
            ->addMeta('notes', 'Important launch checklist discussion.')
            ->addMeta('markers', json_encode([
                ['id' => 'm1', 't' => 6, 'type' => 'important'],
            ], JSON_THROW_ON_ERROR));

        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Launch', $user);
        $folders = (new InMemoryWorkFolderRepository())->add($folder);
        $items = new InMemoryWorkFolderItemRepository();

        $handler = $this->handler(
            $transcription,
            $folders,
            $items,
            completionText: "Synthese\n\n- Checklist a revoir.",
            eventCalls: 1,
            assertPrompt: function (string $prompt): void {
                self::assertStringContainsString('Live capture context:', $prompt);
                self::assertStringContainsString('Important launch checklist discussion.', $prompt);
                self::assertStringContainsString('[00:06] important', $prompt);
                self::assertStringContainsString(
                    'Alice confirmed the launch checklist should be reviewed Friday.',
                    $prompt
                );
                self::assertStringContainsString(
                    'Live capture notes and markers are attention cues',
                    $prompt
                );
            }
        );

        $response = $handler->handle(
            $this->request($workspace, $user, $transcription)->withParsedBody([
                'work_folder_id' => (string) $folder->getId(),
            ])
        );

        self::assertSame(201, $response->getStatusCode());
    }

    public function testServiceRejectsPrivateTranscriptionBeforeProviderOrPersistence(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        [$colleague] = Fixtures::userAndWorkspace();
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);
        $transcription = $this->transcription($workspace, $owner);
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Launch', $owner);
        $items = new InMemoryWorkFolderItemRepository();
        $service = $this->service(
            $items,
            completionText: 'unused',
            completionCalls: 0,
            eventCalls: 0
        );

        try {
            $service->createMemoryItem(
                $transcription,
                $folder,
                $workspace,
                $colleague
            );
            self::fail('The service must reject an owner-private transcription.');
        } catch (LibraryItemNotFoundException) {
            self::assertSame(0, $items->count());
        }
    }

    public function testEmptyFolderMemoryIsNotPersistedOrCharged(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription($workspace, $user);
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Launch',
            $user,
        );
        $items = new InMemoryWorkFolderItemRepository();
        $service = $this->service(
            $items,
            completionText: " \n ",
            completionCalls: 1,
            eventCalls: 0,
        );
        $creditBefore = $workspace->getTotalCreditCount()->value;

        try {
            $service->createMemoryItem(
                $transcription,
                $folder,
                $workspace,
                $user,
            );
            self::fail('An empty provider response must not create folder memory.');
        } catch (ApiException $exception) {
            self::assertStringContainsString('empty', $exception->getMessage());
            self::assertSame(0, $items->count());
            self::assertSame($creditBefore, $workspace->getTotalCreditCount()->value);
        }
    }

    private function handler(
        TranscriptionEntity $transcription,
        InMemoryWorkFolderRepository $folders,
        InMemoryWorkFolderItemRepository $items,
        string $completionText,
        int $completionCalls = 1,
        int $eventCalls = 0,
        ?callable $assertPrompt = null,
    ): CreateTranscriptionWorkFolderMemoryRequestHandler {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ReadLibraryItemCommand::class))
            ->willReturn($transcription);

        return new CreateTranscriptionWorkFolderMemoryRequestHandler(
            new LibraryItemAccessControl($dispatcher),
            $dispatcher,
            $this->validator(),
            $folders,
            $this->service($items, $completionText, $completionCalls, $eventCalls, $assertPrompt)
        );
    }

    private function service(
        InMemoryWorkFolderItemRepository $items,
        string $completionText,
        int $completionCalls,
        int $eventCalls,
        ?callable $assertPrompt = null,
    ): TranscriptionWorkFolderMemoryService {
        $completion = $this->createMock(CompletionServiceInterface::class);
        $completion
            ->expects(self::exactly($completionCalls))
            ->method('generateCompletion')
            ->willReturnCallback(
                function (
                    Model $model,
                    array $params,
                ) use (
                    $completionText,
                    $assertPrompt
                ): Generator {
                    if ($assertPrompt) {
                        $assertPrompt((string) ($params['prompt'] ?? ''));
                    }

                    return $this->completion($completionText, 1.25);
                }
            );

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::exactly($completionCalls))
            ->method('create')
            ->willReturn($completion);

        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::exactly($eventCalls))->method('dispatch');

        $access = new TranscriptionWorkFolderAccessService(
            new LibraryItemReadPolicy(),
            enforceAccess: false,
        );

        return new TranscriptionWorkFolderMemoryService(
            $access,
            new TranscriptionAiGenerator($factory),
            new TranscriptionFolderMemoryPrompt(
                new TranscriptionContentContextBuilder(),
                $access,
            ),
            new TranscriptionWorkFolderMemoryItemFactory(),
            new TranscriptionWorkFolderMemoryWriter(
                $items,
                new WorkspaceCreditRecorder($events),
            ),
        );
    }

    private function validator(): Validator
    {
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        return $validator;
    }

    private function transcription(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $title = 'Discovery call',
        string $text = 'Alice said we should send the proposal next week.'
    ): TranscriptionEntity {
        return new TranscriptionEntity(
            $workspace,
            $user,
            new FileEntity(
                new Storage('local'),
                new ObjectKey('tests/audio.wav'),
                new Url('https://example.test/audio.wav'),
                new Size(128)
            ),
            new Title($title),
            new Transcription($text, 'en', 12.0, [
                ['text' => $text, 'start' => 0.0, 'end' => 12.0],
            ]),
            new Model('whisper-1')
        );
    }

    private function request(
        WorkspaceEntity $workspace,
        UserEntity $user,
        TranscriptionEntity $transcription
    ): ServerRequest {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute('id', (string) $transcription->getId());
    }

    /**
     * @return Generator<int,TextDeltaPart,null,CreditCount>
     */
    private function completion(string $text, float $cost): Generator
    {
        yield new TextDeltaPart($text);

        return new CreditCount($cost);
    }

    /**
     * @return array<string,mixed>
     */
    private function payload(object $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
