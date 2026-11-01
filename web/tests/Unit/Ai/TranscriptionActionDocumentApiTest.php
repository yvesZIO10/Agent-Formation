<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Application\Services\TranscriptionActionDocumentFactory;
use Ai\Application\Services\TranscriptionActionDocumentIdentity;
use Ai\Application\Services\TranscriptionActionDocumentLookup;
use Ai\Application\Services\TranscriptionActionDocumentService;
use Ai\Application\Services\TranscriptionActionDocumentWriter;
use Ai\Application\Services\TranscriptionActionPromptBuilder;
use Ai\Application\Services\TranscriptionAiGenerator;
use Ai\Application\Services\TranscriptionContentContextBuilder;
use Ai\Application\Services\WorkspaceCreditRecorder;
use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Transcription;
use Ai\Domain\ValueObjects\TranscriptionWorkspaceAction;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Generator;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Library\CreateTranscriptionActionDocumentRequestHandler;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class TranscriptionActionDocumentApiTest extends TestCase
{
    public function testCreatesEditorDocumentFromTranscriptionAction(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription($workspace, $user);
        $repo = new InMemoryLibraryItemRepository();

        $handler = $this->handler(
            $transcription,
            $repo,
            completionText: "# Summary\n\nImportant call summary.",
            flushCalls: 1,
            eventCalls: 1
        );

        $response = $handler->handle(
            $this->request($workspace, $user, $transcription)->withParsedBody([
                'action' => 'summary',
            ])
        );
        $payload = $this->payload($response);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('editor_document', $payload['object']);
        self::assertSame('Summary - Discovery call', $payload['title']);
        self::assertSame("# Summary\n\nImportant call summary.", $payload['content']);
        self::assertSame('summary', $payload['params']['transcription_action']);

        $externalId = new ExternalId(sprintf(
            'editor:transcription:%s:action:summary:user:%s',
            $transcription->getId(),
            $user->getId()
        ));
        self::assertSame($payload['id'], (string) $repo->ofExternalId($externalId)->getId());
    }

    public function testMeetingNotesGoIntoThePageThatRecordedTheMeetingWithoutADocumentOfTheirOwn(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription($workspace, $user);
        $repo = new InMemoryLibraryItemRepository();

        // Paid as the document would be (one flush, one credit event), and nothing saved.
        $handler = $this->handler(
            $transcription,
            $repo,
            completionText: "## Decisions\n\n- Send the proposal next week",
            flushCalls: 1,
            eventCalls: 1
        );

        $response = $handler->handle(
            $this->request($workspace, $user, $transcription)->withParsedBody([
                'action' => 'meeting_notes',
                'into_page' => true,
            ])
        );
        $payload = $this->payload($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('transcription_action', $payload['object']);
        self::assertSame("## Decisions\n\n- Send the proposal next week", $payload['markdown']);
        self::assertSame(['header', 'list'], array_column($payload['editor_value']['blocks'], 'type'));
        $this->expectException(\Ai\Domain\Exceptions\LibraryItemNotFoundException::class);
        $repo->ofExternalId(new ExternalId(sprintf(
            'editor:transcription:%s:action:meeting_notes:user:%s',
            $transcription->getId(),
            $user->getId()
        )));
    }

    public function testSecondCallReturnsSameDocumentWithoutOverwritingEdits(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription($workspace, $user);
        $repo = new InMemoryLibraryItemRepository();

        $handler = $this->handler(
            $transcription,
            $repo,
            completionText: "# Summary\n\nFirst generated draft.",
            dispatchCalls: 2,
            validateCalls: 2,
            completionCalls: 1,
            flushCalls: 1,
            eventCalls: 1
        );
        $request = $this->request($workspace, $user, $transcription)->withParsedBody([
            'action' => 'summary',
        ]);

        $first = $this->payload($handler->handle($request));

        $externalId = new ExternalId(sprintf(
            'editor:transcription:%s:action:summary:user:%s',
            $transcription->getId(),
            $user->getId()
        ));
        $document = $repo->ofExternalId($externalId);
        $document->setContent(new Content('Edited user version.'));

        $secondResponse = $handler->handle($request);
        $second = $this->payload($secondResponse);

        self::assertSame(200, $secondResponse->getStatusCode());
        self::assertSame($first['id'], $second['id']);
        self::assertSame('Edited user version.', $second['content']);
    }

    public function testReopensExistingUneditedTableDocumentWithRepairedEditorValue(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription($workspace, $user);
        $repo = new InMemoryLibraryItemRepository();
        $tableMarkdown = implode("\n", [
            '# Action items',
            '',
            '| Action | Owner |',
            '| --- | --- |',
            '| Send proposal | Alice |',
        ]);

        $existing = Fixtures::document($workspace, $user, 'Action items - Discovery call');
        $existing->setExternalId(new ExternalId(sprintf(
            'editor:transcription:%s:action:action_items:user:%s',
            $transcription->getId(),
            $user->getId()
        )));
        $existing->setContent(new Content($tableMarkdown));
        $existing->setEditorValue([
            'blocks' => [[
                'type' => 'paragraph',
                'data' => ['text' => '| Action | Owner | | --- | --- | | Send proposal | Alice |'],
            ]],
        ]);
        $repo->add($existing);

        $handler = $this->handler(
            $transcription,
            $repo,
            completionText: 'unused',
            completionCalls: 0,
            flushCalls: 1
        );

        $response = $handler->handle(
            $this->request($workspace, $user, $transcription)->withParsedBody([
                'action' => 'action_items',
            ])
        );
        $payload = $this->payload($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame((string) $existing->getId(), $payload['id']);
        self::assertSame('table', $payload['editor']['value']['blocks'][1]['type']);
    }

    public function testDifferentActionsCreateDistinctDocuments(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription($workspace, $user);
        $repo = new InMemoryLibraryItemRepository();

        $handler = $this->handler(
            $transcription,
            $repo,
            completionText: 'Generated output.',
            dispatchCalls: 2,
            validateCalls: 2,
            completionCalls: 2,
            flushCalls: 2,
            eventCalls: 2
        );

        $summary = $this->payload($handler->handle(
            $this->request($workspace, $user, $transcription)->withParsedBody([
                'action' => 'summary',
            ])
        ));
        $actions = $this->payload($handler->handle(
            $this->request($workspace, $user, $transcription)->withParsedBody([
                'action' => 'action_items',
            ])
        ));

        self::assertNotSame($summary['id'], $actions['id']);
        self::assertSame('Summary - Discovery call', $summary['title']);
        self::assertSame('Action items - Discovery call', $actions['title']);
    }

    /** @dataProvider transcriptionActions */
    public function testEveryTranscriptionActionSupportsModernCompletionStreams(
        string $action,
        string $expectedTitle,
    ): void {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription($workspace, $user);
        $repo = new InMemoryLibraryItemRepository();
        $handler = $this->handler(
            $transcription,
            $repo,
            completionText: '# Generated document',
            flushCalls: 1,
            eventCalls: 1,
        );

        $response = $handler->handle(
            $this->request($workspace, $user, $transcription)->withParsedBody([
                'action' => $action,
            ])
        );
        $payload = $this->payload($response);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame($expectedTitle . ' - Discovery call', $payload['title']);
        self::assertSame($action, $payload['params']['transcription_action']);
        self::assertSame('# Generated document', $payload['content']);
    }

    public static function transcriptionActions(): iterable
    {
        yield 'summary' => ['summary', 'Summary'];
        yield 'action items' => ['action_items', 'Action items'];
        yield 'meeting notes' => ['meeting_notes', 'Meeting notes'];
        yield 'follow-up email' => ['follow_up_email', 'Follow-up email'];
    }

    public function testEmptyCompletionIsNotPersistedOrCharged(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription($workspace, $user);
        $repo = new InMemoryLibraryItemRepository();
        $service = $this->service(
            $repo,
            completionText: " \n ",
            flushCalls: 0,
            eventCalls: 0,
        );
        $creditBefore = $workspace->getTotalCreditCount()->value;

        try {
            $service->createOrFind(
                $transcription,
                TranscriptionWorkspaceAction::SUMMARY,
                $workspace,
                $user,
            );
            self::fail('An empty provider response must not create a document.');
        } catch (ApiException $exception) {
            self::assertStringContainsString('empty', $exception->getMessage());
            self::assertSame(0, $repo->count());
            self::assertSame($creditBefore, $workspace->getTotalCreditCount()->value);
        }
    }

    public function testActionPromptIncludesLiveCaptureNotesAndMarkers(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription(
            $workspace,
            $user,
            text: 'Alice said the enterprise tier needs a proposal next week.'
        );
        $transcription
            ->addMeta('notes', 'Client asked to prioritize the enterprise pricing discussion.')
            ->addMeta('markers', json_encode([
                ['id' => 'm1', 't' => 4, 'type' => 'decision'],
            ], JSON_THROW_ON_ERROR));

        $handler = $this->handler(
            $transcription,
            new InMemoryLibraryItemRepository(),
            completionText: "# Summary\n\nGenerated from context.",
            flushCalls: 1,
            eventCalls: 1,
            assertPrompt: function (string $prompt): void {
                self::assertStringContainsString('Live capture context:', $prompt);
                self::assertStringContainsString('User notes:', $prompt);
                self::assertStringContainsString(
                    'Client asked to prioritize the enterprise pricing discussion.',
                    $prompt
                );
                self::assertStringContainsString('[00:04] decision', $prompt);
                self::assertStringContainsString(
                    'Alice said the enterprise tier needs a proposal next week.',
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
                'action' => 'summary',
            ])
        );

        self::assertSame(201, $response->getStatusCode());
    }

    public function testInvalidCaptureMarkersJsonDoesNotBreakActionGeneration(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription($workspace, $user);
        $transcription->addMeta('markers', '{bad-json');

        $handler = $this->handler(
            $transcription,
            new InMemoryLibraryItemRepository(),
            completionText: "# Summary\n\nGenerated without markers.",
            flushCalls: 1,
            eventCalls: 1,
            assertPrompt: function (string $prompt): void {
                self::assertStringContainsString("Live capture context:\nNone.", $prompt);
            }
        );

        $response = $handler->handle(
            $this->request($workspace, $user, $transcription)->withParsedBody([
                'action' => 'summary',
            ])
        );

        self::assertSame(201, $response->getStatusCode());
    }

    public function testRejectsInvalidAction(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription($workspace, $user);

        $handler = $this->handler(
            $transcription,
            new InMemoryLibraryItemRepository(),
            completionText: 'unused',
            dispatchCalls: 0,
            completionCalls: 0
        );

        $this->expectException(ValidationException::class);

        $handler->handle(
            $this->request($workspace, $user, $transcription)->withParsedBody([
                'action' => 'bad_action',
            ])
        );
    }

    public function testRejectsMissingTranscription(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $missingId = (string) new Id();

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ReadLibraryItemCommand::class))
            ->willThrowException(new LibraryItemNotFoundException(new Id($missingId)));

        $validator = $this->validator(1);
        $handler = new CreateTranscriptionActionDocumentRequestHandler(
            new LibraryItemAccessControl($dispatcher),
            $dispatcher,
            $validator,
            $this->service(new InMemoryLibraryItemRepository(), completionCalls: 0)
        );

        $this->expectException(NotFoundException::class);

        $handler->handle(
            $this->request($workspace, $user, $this->transcription($workspace, $user))
                ->withAttribute('id', $missingId)
                ->withParsedBody(['action' => 'summary'])
        );
    }

    public function testRejectsTranscriptionFromAnotherWorkspace(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [$otherUser, $otherWorkspace] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription($otherWorkspace, $otherUser);

        $handler = $this->handler(
            $transcription,
            new InMemoryLibraryItemRepository(),
            completionText: 'unused',
            completionCalls: 0
        );

        $this->expectException(NotFoundException::class);

        $handler->handle(
            $this->request($workspace, $user, $transcription)->withParsedBody([
                'action' => 'summary',
            ])
        );
    }

    public function testRejectsUnreadableTranscription(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        [$otherUser] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription($workspace, $owner);

        $handler = $this->handler(
            $transcription,
            new InMemoryLibraryItemRepository(),
            completionText: 'unused',
            completionCalls: 0
        );

        $this->expectException(HttpException::class);

        $handler->handle(
            $this->request($workspace, $otherUser, $transcription)->withParsedBody([
                'action' => 'summary',
            ])
        );
    }

    public function testServiceRejectsPrivateTranscriptionBeforeProviderOrPersistence(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        [$colleague] = Fixtures::userAndWorkspace();
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);
        $transcription = $this->transcription($workspace, $owner);
        $repo = new InMemoryLibraryItemRepository();
        $service = $this->service(
            $repo,
            completionCalls: 0,
            flushCalls: 0,
            eventCalls: 0
        );

        try {
            $service->createOrFind(
                $transcription,
                TranscriptionWorkspaceAction::SUMMARY,
                $workspace,
                $colleague
            );
            self::fail('The service must reject an owner-private transcription.');
        } catch (LibraryItemNotFoundException) {
            self::assertSame(0, $repo->count());
        }
    }

    private function handler(
        TranscriptionEntity $transcription,
        InMemoryLibraryItemRepository $repo,
        string $completionText,
        int $dispatchCalls = 1,
        int $validateCalls = 1,
        int $completionCalls = 1,
        int $flushCalls = 0,
        int $eventCalls = 0,
        ?callable $assertPrompt = null,
    ): CreateTranscriptionActionDocumentRequestHandler {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->expects(self::exactly($dispatchCalls))
            ->method('dispatch')
            ->with(self::isInstanceOf(ReadLibraryItemCommand::class))
            ->willReturn($transcription);

        return new CreateTranscriptionActionDocumentRequestHandler(
            new LibraryItemAccessControl($dispatcher),
            $dispatcher,
            $this->validator($validateCalls),
            $this->service(
                $repo,
                $completionText,
                $completionCalls,
                $flushCalls,
                $eventCalls,
                $assertPrompt
            )
        );
    }

    private function service(
        InMemoryLibraryItemRepository $repo,
        string $completionText = '',
        int $completionCalls = 1,
        int $flushCalls = 0,
        int $eventCalls = 0,
        ?callable $assertPrompt = null,
    ): TranscriptionActionDocumentService {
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

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::exactly($flushCalls))->method('flush');

        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::exactly($eventCalls))->method('dispatch');

        $formatter = new EditorDocumentFormatter();
        $identity = new TranscriptionActionDocumentIdentity();
        $prompts = new TranscriptionActionPromptBuilder(
            new TranscriptionContentContextBuilder()
        );
        $credits = new WorkspaceCreditRecorder($events);

        return new TranscriptionActionDocumentService(
            new LibraryItemReadPolicy(),
            new TranscriptionActionDocumentLookup($repo, $em, $formatter, $identity),
            new TranscriptionAiGenerator($factory),
            $prompts,
            new TranscriptionActionDocumentFactory(
                $formatter,
                $identity,
                $prompts,
            ),
            new TranscriptionActionDocumentWriter($repo, $em, $credits),
        );
    }

    private function validator(int $calls): Validator
    {
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::exactly($calls))->method('validateRequest');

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
