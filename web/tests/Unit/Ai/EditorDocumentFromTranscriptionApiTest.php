<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Transcription;
use Ai\Domain\ValueObjects\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Editor\CreateEditorDocumentFromTranscriptionRequestHandler;
use Presentation\Validation\Validator;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class EditorDocumentFromTranscriptionApiTest extends TestCase
{
    public function testCreatesEditorDocumentFromTranscription(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription(
            $workspace,
            $user,
            'Discovery call',
            'Hello from the recorded call.'
        );

        $repo = new InMemoryLibraryItemRepository();
        $handler = $this->handler(
            $transcription,
            $repo,
            $this->entityManagerFlushesOnce()
        );

        $response = $handler->handle(
            $this->request($workspace, $user)->withParsedBody([
                'transcription_id' => (string) $transcription->getId(),
            ])
        );

        $payload = $this->payload($response);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('editor_document', $payload['object']);
        self::assertSame('Discovery call', $payload['title']);
        self::assertSame('Hello from the recorded call.', $payload['content']);
        self::assertSame('paragraph', $payload['editor']['value']['blocks'][0]['type']);

        $externalId = new ExternalId(sprintf(
            'editor:transcription:%s:user:%s',
            $transcription->getId(),
            $user->getId()
        ));
        self::assertSame($payload['id'], (string) $repo->ofExternalId($externalId)->getId());
    }

    public function testReopensExistingEditorDocumentForSameTranscription(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription(
            $workspace,
            $user,
            'Weekly sync',
            'Existing editable transcript.'
        );

        $repo = new InMemoryLibraryItemRepository();
        $handler = $this->handler(
            $transcription,
            $repo,
            $this->entityManagerFlushesOnce(),
            2
        );
        $request = $this->request($workspace, $user)->withParsedBody([
            'transcription_id' => (string) $transcription->getId(),
        ]);

        $first = $this->payload($handler->handle($request));
        $secondResponse = $handler->handle($request);
        $second = $this->payload($secondResponse);

        self::assertSame(200, $secondResponse->getStatusCode());
        self::assertSame($first['id'], $second['id']);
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

        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        $handler = new CreateEditorDocumentFromTranscriptionRequestHandler(
            new LibraryItemAccessControl($dispatcher),
            $dispatcher,
            $validator,
            new InMemoryLibraryItemRepository(),
            $this->entityManagerNeverFlushes(),
            new LibraryItemReadPolicy()
        );

        $this->expectException(NotFoundException::class);

        $handler->handle(
            $this->request($workspace, $user)->withParsedBody([
                'transcription_id' => $missingId,
            ])
        );
    }

    public function testRejectsTranscriptionFromAnotherWorkspace(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [$otherUser, $otherWorkspace] = Fixtures::userAndWorkspace();
        $transcription = $this->transcription(
            $otherWorkspace,
            $otherUser,
            'Other workspace',
            'This should not be readable here.'
        );

        $handler = $this->handler(
            $transcription,
            new InMemoryLibraryItemRepository(),
            $this->entityManagerNeverFlushes()
        );

        $this->expectException(NotFoundException::class);

        $handler->handle(
            $this->request($workspace, $user)->withParsedBody([
                'transcription_id' => (string) $transcription->getId(),
            ])
        );
    }

    public function testRejectsColleaguePrivateTranscriptionBeforePersistence(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        [$colleague] = Fixtures::userAndWorkspace();
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);
        $transcription = $this->transcription(
            $workspace,
            $owner,
            'Private recorded call',
            'PRIVATE-TRANSCRIPT-MUST-NOT-BE-COPIED'
        );
        $transcription->setVisibility(Visibility::PRIVATE);

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->willReturn($transcription);
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $documents = $this->createMock(LibraryItemRepositoryInterface::class);
        $documents->expects(self::never())->method('ofExternalId');
        $documents->expects(self::never())->method('add');

        $handler = new CreateEditorDocumentFromTranscriptionRequestHandler(
            new LibraryItemAccessControl($dispatcher, new LibraryItemReadPolicy()),
            $dispatcher,
            $validator,
            $documents,
            $this->entityManagerNeverFlushes(),
            new LibraryItemReadPolicy()
        );

        try {
            $handler->handle(
                $this->request($workspace, $colleague)->withParsedBody([
                    'transcription_id' => (string) $transcription->getId(),
                ])
            );
            self::fail('A colleague must not transform an owner-private transcription.');
        } catch (NotFoundException $error) {
            self::assertSame('transcription_id', $error->param);
            self::assertSame('resource_not_found', $error->errorCode);
        }
    }

    private function handler(
        TranscriptionEntity $transcription,
        InMemoryLibraryItemRepository $repo,
        EntityManagerInterface $em,
        int $dispatchCalls = 1
    ): CreateEditorDocumentFromTranscriptionRequestHandler {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->expects(self::exactly($dispatchCalls))
            ->method('dispatch')
            ->with(self::isInstanceOf(ReadLibraryItemCommand::class))
            ->willReturn($transcription);

        $validator = $this->createMock(Validator::class);
        $validator->expects(self::exactly($dispatchCalls))->method('validateRequest');

        return new CreateEditorDocumentFromTranscriptionRequestHandler(
            new LibraryItemAccessControl($dispatcher),
            $dispatcher,
            $validator,
            $repo,
            $em,
            new LibraryItemReadPolicy()
        );
    }

    private function transcription(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $title,
        string $text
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
            new Transcription($text, 'en', 1.5, [
                ['text' => $text, 'start' => 0.0, 'end' => 1.5],
            ]),
            new Model('whisper-1')
        );
    }

    private function request(WorkspaceEntity $workspace, UserEntity $user): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user);
    }

    private function entityManagerFlushesOnce(): EntityManagerInterface
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        return $em;
    }

    private function entityManagerNeverFlushes(): EntityManagerInterface
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');

        return $em;
    }

    /**
     * @return array<string,mixed>
     */
    private function payload(object $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
