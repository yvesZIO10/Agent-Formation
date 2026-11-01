<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Application\Services\EditorDocumentMergeService;
use Ai\Application\Services\EditorDocumentRevisionService;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Content;
use Billing\Domain\Services\BillingService;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\EventStream\Streamer;
use Presentation\RequestHandlers\Api\Editor\CreateEditorConversationRequestHandler;
use Presentation\RequestHandlers\Api\Editor\CreateEditorDocumentRequestHandler;
use Presentation\RequestHandlers\Api\Editor\CreateEditorDocumentFromMessageRequestHandler;
use Presentation\RequestHandlers\Api\Editor\CreateEditorReviewCommentRequestHandler;
use Presentation\RequestHandlers\Api\Editor\GenerateEditorInlineAiRequestHandler;
use Presentation\RequestHandlers\Api\Editor\UpdateEditorDocumentRequestHandler;
use Presentation\RequestHandlers\Api\Editor\UpdateEditorReviewRequestHandler;
use Presentation\RequestHandlers\App\EditorView;
use Presentation\Resources\Api\EditorDocumentResource;
use Presentation\Validation\Validator;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use Tests\Support\InMemoryWorkFolderRepository;
use Tests\Support\InMemoryWorkFolderTaskRepository;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Application\Services\EditorReviewStateService;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

final class EditorDocumentsApiTest extends TestCase
{
    public function testCreateEditorDocumentPersistsPlateValueAndMarkdown(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $repo = new InMemoryLibraryItemRepository();
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $handler = new CreateEditorDocumentRequestHandler(
            $this->accessControl(),
            $this->createMock(Dispatcher::class),
            $validator,
            $repo,
            $em
        );

        $response = $handler->handle(
            $this->request($workspace, $user)->withParsedBody([
                'title' => 'Draft from editor',
                'content' => 'Hello **editor**',
                'editor_value' => [
                    ['type' => 'p', 'children' => [['text' => 'Hello editor']]],
                ],
            ])
        );

        $payload = $this->payload($response);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('Draft from editor', $payload['title']);
        self::assertSame('Hello **editor**', $payload['content']);
        self::assertSame(1, $payload['editor']['version']);
        self::assertSame('paragraph', $payload['editor']['value']['blocks'][0]['type']);
    }

    public function testADocumentCreatedFromItsFolderLivesInItAndNeverInAnotherWorkspacesFolder(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $client = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'ADS', $user);
        $folder = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Site web', $user))->setParent($client);
        [$stranger, $otherWorkspace] = Fixtures::userAndWorkspace();
        $foreign = new WorkFolderEntity($otherWorkspace, WorkFolderType::PROJECT, 'Ailleurs', $stranger);
        $documents = new InMemoryLibraryItemRepository();
        $handler = new CreateEditorDocumentRequestHandler(
            $this->accessControl(),
            $this->createMock(Dispatcher::class),
            $this->createMock(Validator::class),
            $documents,
            $this->createMock(EntityManagerInterface::class),
            null,
            (new InMemoryWorkFolderRepository())->add($client)->add($folder)->add($foreign)
        );

        $payload = $this->payload($handler->handle(
            $this->request($workspace, $user)->withParsedBody(['title' => 'Note', 'work_folder_id' => (string) $folder->getId()])
        ));

        // In the folder itself, so its sharing applies; named in the breadcrumb.
        self::assertSame($folder, $documents->ofId(new \Shared\Domain\ValueObjects\Id($payload['id']))->getWorkFolder());
        self::assertSame('Site web', $payload['work_folder']['name']);
        self::assertSame('ADS', $payload['work_folder']['parent_name']);

        $this->expectException(\Presentation\Exceptions\NotFoundException::class);
        $handler->handle(
            $this->request($workspace, $user)->withParsedBody(['title' => 'Fuite', 'work_folder_id' => (string) $foreign->getId()])
        );
    }

    public function testADocumentWrittenFromAFoldersChatLivesInThatFolder(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Site web', $user);
        $conversation = Fixtures::conversation($workspace, $user);
        $conversation->setWorkFolder($folder);
        $message = Fixtures::assistantMessage($conversation, Fixtures::userMessage($conversation, $user, 'Résume'));
        $message->setContent(new Content('# Résumé'));

        $documents = new InMemoryLibraryItemRepository();
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturn($message);

        $response = (new CreateEditorDocumentFromMessageRequestHandler(
            $this->createMock(Validator::class),
            $documents,
            $em,
            new LibraryItemAccessControl($this->createMock(Dispatcher::class)),
            new LibraryItemReadPolicy(),
            new EditorDocumentFormatter()
        ))->handle($this->request($workspace, $user)->withParsedBody(['message_id' => (string) $message->getId()]));

        self::assertSame($folder, $documents->ofId(new \Shared\Domain\ValueObjects\Id($this->payload($response)['id']))->getWorkFolder());
    }

    public function testAVersionCountsTheBlocksItAddedRemovedAndChanged(): void
    {
        $block = fn (string $id, string $text): array => ['id' => $id, 'type' => 'paragraph', 'data' => ['text' => $text]];

        self::assertSame(
            ['added' => 1, 'removed' => 1, 'changed' => 1],
            \Presentation\RequestHandlers\Api\Editor\ListEditorRevisionsRequestHandler::changes(
                [$block('a', 'Brief'), $block('b', 'Old'), $block('c', 'Gone')],
                [$block('a', 'Brief'), $block('b', 'New'), $block('d', 'Added by the assistant')]
            )
        );
    }

    public function testUpdateEditorDocumentSyncsMarkdownAndPlateValue(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = Fixtures::document($workspace, $user, 'Initial');
        $document->setContent(new Content('Initial content'));

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ReadLibraryItemCommand::class))
            ->willReturn($document);

        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $em = $this->editorEntityManager();
        $em->expects(self::once())->method('flush');

        $handler = new UpdateEditorDocumentRequestHandler(
            new LibraryItemAccessControl($dispatcher),
            $dispatcher,
            $validator,
            $em,
            new EditorDocumentMergeService(),
            new EditorDocumentRevisionService($em)
        );

        $response = $handler->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $document->getId())
                ->withParsedBody([
                    'title' => 'Updated title',
                    'content' => 'Updated markdown',
                    'editor_value' => [
                        ['type' => 'p', 'children' => [['text' => 'Updated markdown']]],
                    ],
                    'editor_version' => 1,
                ])
        );

        $payload = $this->payload($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Updated title', $payload['title']);
        self::assertSame('Updated markdown', $payload['content']);
        self::assertSame('paragraph', $payload['editor']['value']['blocks'][0]['type']);
    }

    public function testUpdateTaskDocumentTitleSyncsLinkedTaskTitle(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website', $user);
        $document = Fixtures::document($workspace, $user, 'Initial task title');
        $task = new WorkFolderTaskEntity($folder, 'Initial task title', $document, $user);
        $document->addMeta('work_folder_task_id', (string) $task->getId());

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ReadLibraryItemCommand::class))
            ->willReturn($document);

        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $em = $this->editorEntityManager($task);
        $em->expects(self::once())->method('flush');

        $handler = new UpdateEditorDocumentRequestHandler(
            new LibraryItemAccessControl($dispatcher),
            $dispatcher,
            $validator,
            $em,
            new EditorDocumentMergeService(),
            new EditorDocumentRevisionService($em)
        );

        $response = $handler->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $document->getId())
                ->withParsedBody([
                    'title' => 'Renamed task document',
                    'content' => 'Task body',
                    'editor_value' => [
                        ['type' => 'p', 'children' => [['text' => 'Task body']]],
                    ],
                    'editor_version' => 1,
                ])
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Renamed task document', $task->getTitle());
    }

    public function testUpdateEditorDocumentRejectsStaleEditorVersion(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = Fixtures::document($workspace, $user, 'Initial');
        $document->setEditorValue(['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Current']]]], 2);

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ReadLibraryItemCommand::class))
            ->willReturn($document);

        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $em = $this->editorEntityManager(expectRevision: false);
        $em->expects(self::never())->method('flush');

        $handler = new UpdateEditorDocumentRequestHandler(
            new LibraryItemAccessControl($dispatcher),
            $dispatcher,
            $validator,
            $em,
            new EditorDocumentMergeService(),
            new EditorDocumentRevisionService($em)
        );

        $response = $handler->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $document->getId())
                ->withParsedBody([
                    'content' => 'Stale markdown',
                    'editor_value' => ['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Stale']]]],
                    'editor_version' => 1,
                ])
        );

        $payload = $this->payload($response);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('Initial', $payload['document']['title']);
        self::assertSame(3, $payload['document']['editor']['version']);
    }

    public function testUpdateEditorDocumentMergesAStaleSaveSentAsJson(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = Fixtures::document($workspace, $user, 'Initial');
        // Version 3: another save changed the first block.
        $document->setEditorValue(['blocks' => [
            ['id' => 'a', 'type' => 'paragraph', 'data' => ['text' => 'Changed elsewhere']],
            ['id' => 'b', 'type' => 'quote', 'data' => ['text' => 'Une citation pour le filet.']],
        ]], 2);

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ReadLibraryItemCommand::class))
            ->willReturn($document);

        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $em = $this->editorEntityManager();
        $em->expects(self::once())->method('flush');

        $handler = new UpdateEditorDocumentRequestHandler(
            new LibraryItemAccessControl($dispatcher),
            $dispatcher,
            $validator,
            $em,
            new EditorDocumentMergeService(),
            new EditorDocumentRevisionService($em)
        );

        // As a page sends it: JSON, decoded into objects, written on version 2
        // and changing only the second block.
        $response = $handler->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $document->getId())
                ->withParsedBody(json_decode(json_encode([
                    'editor_version' => 2,
                    'base_editor_value' => ['blocks' => [
                        ['id' => 'a', 'type' => 'paragraph', 'data' => ['text' => 'Written here']],
                        ['id' => 'b', 'type' => 'quote', 'data' => ['text' => 'Une citation pour le filet.']],
                    ]],
                    'editor_value' => ['blocks' => [
                        ['id' => 'a', 'type' => 'paragraph', 'data' => ['text' => 'Written here']],
                        ['id' => 'b', 'type' => 'quote', 'data' => ['text' => 'Une citation réécrite.']],
                    ]],
                ], JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR))
        );

        $payload = $this->payload($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('merged', $payload['collaboration']['status']);
        self::assertSame(
            ['Changed elsewhere', 'Une citation réécrite.'],
            array_column(array_column($payload['editor']['value']['blocks'], 'data'), 'text')
        );
    }

    public function testCreateEditorConversationCopiesWorkFolderTaskContext(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = Fixtures::document($workspace, $user, 'Task document');
        $document
            ->addMeta('work_folder_id', '019e83d8-bd16-7058-9b6b-127134288b4e')
            ->addMeta('work_folder_parent_id', '019e83d8-bd16-7058-9b6b-127134288b4f')
            ->addMeta('work_folder_task_id', '019e83d8-bd16-7058-9b6b-127134288b50');

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ReadLibraryItemCommand::class))
            ->willReturn($document);

        $repo = new InMemoryLibraryItemRepository();
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $response = (new CreateEditorConversationRequestHandler(
            new LibraryItemAccessControl($dispatcher),
            $dispatcher,
            $repo,
            $em
        ))->handle(
            $this->request($workspace, $user)->withAttribute('id', (string) $document->getId())
        );

        $payload = $this->payload($response);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('019e83d8-bd16-7058-9b6b-127134288b4e', $payload['meta']['work_folder_id']);
        self::assertSame('019e83d8-bd16-7058-9b6b-127134288b4f', $payload['meta']['work_folder_parent_id']);
        self::assertSame('019e83d8-bd16-7058-9b6b-127134288b50', $payload['meta']['work_folder_task_id']);
    }

    public function testEditorDocumentResourceCarriesWorkFolderNavigationMeta(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = Fixtures::document($workspace, $user, 'Task document');

        $resource = new EditorDocumentResource($document, extra: [
            'work_folder' => [
                'id' => '019e83d8-bd16-7058-9b6b-127134288b4e',
                'href' => '/app/work-folders/019e83d8-bd16-7058-9b6b-127134288b4e',
                'name' => 'Site web',
                'task_id' => '019e83d8-bd16-7058-9b6b-127134288b50',
                'source_task_id' => '019e83d8-bd16-7058-9b6b-127134288b51',
                'parent_id' => '019e83d8-bd16-7058-9b6b-127134288b4f',
                'parent_href' => '/app/work-folders/019e83d8-bd16-7058-9b6b-127134288b4f',
                'parent_name' => 'ADS',
            ],
        ]);

        $payload = $resource->jsonSerialize();

        self::assertSame('/app/work-folders/019e83d8-bd16-7058-9b6b-127134288b4e', $payload['work_folder']['href']);
        self::assertSame('Site web', $payload['work_folder']['name']);
        self::assertSame('019e83d8-bd16-7058-9b6b-127134288b50', $payload['work_folder']['task_id']);
        self::assertSame('019e83d8-bd16-7058-9b6b-127134288b51', $payload['work_folder']['source_task_id']);
        self::assertSame('/app/work-folders/019e83d8-bd16-7058-9b6b-127134288b4f', $payload['work_folder']['parent_href']);
        self::assertSame('ADS', $payload['work_folder']['parent_name']);
    }

    public function testEditorDocumentResourceBuildsWorkFolderNavigationMetaFromDocumentMeta(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = Fixtures::document($workspace, $user, 'Task document');
        $document
            ->addMeta('work_folder_id', '019e83d8-bd16-7058-9b6b-127134288b4e')
            ->addMeta('work_folder_name', 'Site web')
            ->addMeta('work_folder_task_id', '019e83d8-bd16-7058-9b6b-127134288b50')
            ->addMeta('work_folder_source_task_id', '019e83d8-bd16-7058-9b6b-127134288b51')
            ->addMeta('work_folder_parent_id', '019e83d8-bd16-7058-9b6b-127134288b4f')
            ->addMeta('work_folder_parent_name', 'ADS');

        $payload = (new EditorDocumentResource($document))->jsonSerialize();

        self::assertSame('019e83d8-bd16-7058-9b6b-127134288b4e', $payload['work_folder']['id']);
        self::assertSame('/app/work-folders/019e83d8-bd16-7058-9b6b-127134288b4e', $payload['work_folder']['href']);
        self::assertSame('Site web', $payload['work_folder']['name']);
        self::assertSame('019e83d8-bd16-7058-9b6b-127134288b50', $payload['work_folder']['task_id']);
        self::assertSame('019e83d8-bd16-7058-9b6b-127134288b51', $payload['work_folder']['source_task_id']);
        self::assertSame('019e83d8-bd16-7058-9b6b-127134288b4f', $payload['work_folder']['parent_id']);
        self::assertSame('/app/work-folders/019e83d8-bd16-7058-9b6b-127134288b4f', $payload['work_folder']['parent_href']);
        self::assertSame('ADS', $payload['work_folder']['parent_name']);
    }

    public function testADeadLinkToADocumentSaysSoInsteadOfCreatingAnEmptyOne(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willThrowException(new \Ai\Domain\Exceptions\LibraryItemNotFoundException(new \Shared\Domain\ValueObjects\Id()));
        $registry = $this->getMockBuilder(\Shared\Infrastructure\Services\ModelRegistry::class)
            ->disableOriginalConstructor()->onlyMethods(['offsetGet'])->getMock();
        $registry->method('offsetGet')->willReturn([]);
        $accessControl = $this->getMockBuilder(LibraryItemAccessControl::class)->disableOriginalConstructor()->getMock();

        $response = (new EditorView($dispatcher, $accessControl, $registry, new EditorDocumentFormatter(), new InMemoryWorkFolderTaskRepository()))
            ->handle($this->request($workspace, $user)->withAttribute('id', '01a0f77f-2691-70ea-b7bc-ad4e61ef4b9a'));

        // r08: no redirect to /app/editor, which made a new « Untitled » document at every dead link.
        self::assertInstanceOf(\Presentation\Response\ViewResponse::class, $response);
        self::assertSame('/templates/app/editor-missing.twig', $response->getTemplate());
    }

    public function testEditorViewFallsBackToLinkedTaskTitleForUntitledTaskDocument(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Site web', $user);
        $document = Fixtures::document($workspace, $user, '');
        $task = new WorkFolderTaskEntity($folder, 'Relancer Yves', $document, $user);
        $document
            ->addMeta('work_folder_id', (string) $folder->getId())
            ->addMeta('work_folder_name', 'Site web')
            ->addMeta('work_folder_task_id', (string) $task->getId());

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ReadLibraryItemCommand::class))
            ->willReturn($document);

        $accessControl = $this->getMockBuilder(LibraryItemAccessControl::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isGranted'])
            ->getMock();
        $accessControl
            ->expects(self::once())
            ->method('isGranted')
            ->willReturn(true);

        $registry = $this->getMockBuilder(\Shared\Infrastructure\Services\ModelRegistry::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['offsetGet'])
            ->getMock();
        $registry
            ->expects(self::once())
            ->method('offsetGet')
            ->with('directory')
            ->willReturn([]);

        $response = (new EditorView(
            $dispatcher,
            $accessControl,
            $registry,
            new EditorDocumentFormatter(),
            (new InMemoryWorkFolderTaskRepository())->add($task)
        ))->handle(
            $this->request($workspace, $user)->withAttribute('id', (string) $document->getId())
        );

        self::assertInstanceOf(\Presentation\Response\ViewResponse::class, $response);
        self::assertSame('/templates/app/editor.twig', $response->getTemplate());
        self::assertSame('/app/work-folders/' . (string) $folder->getId(), $response->getData()['editor_work_folder_href']);

        $payload = $response->getData()['document']->jsonSerialize();
        self::assertSame('Relancer Yves', $payload['title']);
        self::assertSame('Relancer Yves', $payload['work_folder']['task_title']);
        self::assertSame((string) $task->getId(), $payload['work_folder']['task_id']);
    }

    public function testCreateEditorDocumentFromMessageCarriesWorkFolderContext(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $conversation
            ->addMeta('work_folder_id', '019e83d8-bd16-7058-9b6b-127134288b4e')
            ->addMeta('work_folder_name', 'Site web')
            ->addMeta('work_folder_parent_id', '019e83d8-bd16-7058-9b6b-127134288b4f')
            ->addMeta('work_folder_parent_name', 'ADS')
            ->addMeta('work_folder_task_id', '019e83d8-bd16-7058-9b6b-127134288b50');

        $parent = Fixtures::userMessage($conversation, $user, 'Prepare a summary');
        $message = Fixtures::assistantMessage($conversation, $parent);
        $message->setContent(new Content('# Project summary'));

        $documents = new InMemoryLibraryItemRepository();
        $em = $this->createMock(EntityManagerInterface::class);
        $em
            ->expects(self::once())
            ->method('find')
            ->with(self::anything(), self::callback(
                fn($id): bool => (string) $id === (string) $message->getId()
            ))
            ->willReturn($message);
        $em->expects(self::once())->method('flush');

        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        $handler = new CreateEditorDocumentFromMessageRequestHandler(
            $validator,
            $documents,
            $em,
            new LibraryItemAccessControl($this->createMock(Dispatcher::class)),
            new LibraryItemReadPolicy(),
            new EditorDocumentFormatter()
        );

        $response = $handler->handle(
            $this->request($workspace, $user)
                ->withParsedBody(['message_id' => (string) $message->getId()])
        );

        $payload = $this->payload($response);
        $document = $documents->ofId(new \Shared\Domain\ValueObjects\Id($payload['id']));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('019e83d8-bd16-7058-9b6b-127134288b4e', $document->getMeta('work_folder_id'));
        self::assertSame('Site web', $document->getMeta('work_folder_name'));
        self::assertSame('019e83d8-bd16-7058-9b6b-127134288b4f', $document->getMeta('work_folder_parent_id'));
        self::assertSame('ADS', $document->getMeta('work_folder_parent_name'));
        self::assertSame('019e83d8-bd16-7058-9b6b-127134288b50', $document->getMeta('work_folder_source_task_id'));
        self::assertNull($document->getMeta('work_folder_task_id'));
    }

    public function testEditorViewDistinguishesTaskDocumentFromFolderDocument(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $taskDocument = Fixtures::document($workspace, $user, 'Task document')
            ->addMeta('work_folder_id', '019e83d8-bd16-7058-9b6b-127134288b4e')
            ->addMeta('work_folder_task_id', '019e83d8-bd16-7058-9b6b-127134288b50');
        $folderDocument = Fixtures::document($workspace, $user, 'Folder document')
            ->addMeta('work_folder_id', '019e83d8-bd16-7058-9b6b-127134288b4e')
            ->addMeta('work_folder_source_task_id', '019e83d8-bd16-7058-9b6b-127134288b50');

        $view = (new \ReflectionClass(EditorView::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(EditorView::class, 'workFolderMeta');

        $taskMeta = $method->invoke($view, $taskDocument);
        $folderMeta = $method->invoke($view, $folderDocument);

        self::assertSame('019e83d8-bd16-7058-9b6b-127134288b50', $taskMeta['task_id']);
        self::assertArrayNotHasKey('source_task_id', $taskMeta);
        self::assertArrayNotHasKey('task_id', $folderMeta);
        self::assertSame('019e83d8-bd16-7058-9b6b-127134288b50', $folderMeta['source_task_id']);
    }

    public function testUpdateEditorReviewPersistsCommentsAndIncrementsVersion(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = Fixtures::document($workspace, $user, 'Initial');

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ReadLibraryItemCommand::class))
            ->willReturn($document);

        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $handler = new UpdateEditorReviewRequestHandler(
            new LibraryItemAccessControl($dispatcher),
            $dispatcher,
            $validator,
            $em
        );

        $response = $handler->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $document->getId())
                ->withParsedBody(json_decode(json_encode([
                    'version' => 1,
                    'state' => [
                        'comments' => [
                            [
                                'id' => 'comment-1',
                                'block_id' => 'block-1',
                                'text' => 'Needs sharper wording.',
                            ],
                        ],
                        'suggestions' => [],
                    ],
                ], JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR))
        );

        $payload = $this->payload($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, $payload['version']);
        self::assertSame('comment-1', $payload['state']['comments'][0]['id']);
    }

    public function testUpdateEditorReviewRejectsStaleVersion(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = Fixtures::document($workspace, $user, 'Initial');
        $document->setEditorReviewState(['comments' => [['id' => 'current']]], 2);

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ReadLibraryItemCommand::class))
            ->willReturn($document);

        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');

        $handler = new UpdateEditorReviewRequestHandler(
            new LibraryItemAccessControl($dispatcher),
            $dispatcher,
            $validator,
            $em
        );

        $response = $handler->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $document->getId())
                ->withParsedBody(json_decode(json_encode([
                    'version' => 1,
                    'state' => [
                        'comments' => [['id' => 'stale']],
                        'suggestions' => [],
                    ],
                ], JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR))
        );

        $payload = $this->payload($response);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(3, $payload['version']);
        self::assertSame('current', $payload['state']['comments'][0]['id']);
    }

    public function testCreateEditorReviewCommentPersistsComment(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = Fixtures::document($workspace, $user, 'Initial');

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ReadLibraryItemCommand::class))
            ->willReturn($document);

        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $handler = new CreateEditorReviewCommentRequestHandler(
            new LibraryItemAccessControl($dispatcher),
            $dispatcher,
            $validator,
            $em,
            new EditorReviewStateService()
        );

        $response = $handler->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $document->getId())
                ->withParsedBody(json_decode(json_encode([
                    'target' => [
                        'block_id' => 'block-1',
                        'block_index' => 0,
                        'excerpt' => 'Important section',
                        'range' => ['start' => 0, 'end' => 9],
                    ],
                    'text' => 'Needs more precision.',
                ], JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR))
        );

        $payload = $this->payload($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $payload['version']);
        self::assertSame('block-1', $payload['comment']['block_id']);
        self::assertSame('Needs more precision.', $payload['comment']['messages'][0]['text']);
        self::assertSame($payload['comment']['id'], $payload['state']['comments'][0]['id']);
    }

    public function testInlineAiHandlerBuildsStreamResponseWithDocumentTitleValueObject(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = Fixtures::document($workspace, $user, 'Document title');

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ReadLibraryItemCommand::class))
            ->willReturn($document);

        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $modelAccess = $this->createMock(WorkspaceModelAccessService::class);
        $modelAccess
            ->expects(self::once())
            ->method('isAccessible')
            ->with($workspace, 'test-document-model', 'llm')
            ->willReturn(true);

        $handler = new GenerateEditorInlineAiRequestHandler(
            new LibraryItemAccessControl($dispatcher),
            $dispatcher,
            $validator,
            $this->createMock(AiServiceFactoryInterface::class),
            new Streamer(),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(EventDispatcherInterface::class),
            $modelAccess
        );

        $response = $handler->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $document->getId())
                ->withParsedBody([
                    'action' => 'improve',
                    'selection' => 'Hello',
                    'block_markdown' => 'Hello',
                    'document_context' => 'Hello',
                ])
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));
    }

    /** 28/10: the editor's AI ran on an empty balance and was only billed afterwards. */
    public function testInlineAiRefusesAnEmptyBalanceBeforeTheStreamOpens(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = Fixtures::document($workspace, $user, 'Document title');

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturn($document);
        $modelAccess = $this->createMock(WorkspaceModelAccessService::class);
        $modelAccess->method('isAccessible')->willReturn(true);
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::once())->method('assertCanConsume')
            ->willThrowException(new InsufficientCreditsException());
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');

        $handler = new GenerateEditorInlineAiRequestHandler(
            new LibraryItemAccessControl($dispatcher),
            $dispatcher,
            $this->createMock(Validator::class),
            $factory,
            new Streamer(),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(EventDispatcherInterface::class),
            $modelAccess,
            $billing,
        );

        $this->expectException(InsufficientCreditsException::class);
        $handler->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $document->getId())
                ->withParsedBody(['action' => 'improve', 'selection' => 'Hello'])
        );
    }

    private function accessControl(): LibraryItemAccessControl
    {
        return new LibraryItemAccessControl($this->createMock(Dispatcher::class));
    }

    private function editorEntityManager(
        ?WorkFolderTaskEntity $linkedTask = null,
        bool $expectRevision = true
    ): EntityManagerInterface {
        $em = $this->createMock(EntityManagerInterface::class);

        if ($linkedTask) {
            $em
                ->expects(self::once())
                ->method('find')
                ->with(WorkFolderTaskEntity::class, self::callback(
                    fn($id): bool => (string) $id === (string) $linkedTask->getId()
                ))
                ->willReturn($linkedTask);
        }

        if ($expectRevision) {
            $query = $this->getMockBuilder(Query::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['getOneOrNullResult'])
                ->getMock();
            $query->expects(self::once())->method('getOneOrNullResult')->willReturn(null);

            $qb = $this->getMockBuilder(QueryBuilder::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['where', 'setParameter', 'orderBy', 'setMaxResults', 'getQuery'])
                ->getMock();
            $qb->method('where')->willReturnSelf();
            $qb->method('setParameter')->willReturnSelf();
            $qb->method('orderBy')->willReturnSelf();
            $qb->method('setMaxResults')->willReturnSelf();
            $qb->expects(self::once())->method('getQuery')->willReturn($query);

            $repository = $this->getMockBuilder(EntityRepository::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['createQueryBuilder'])
                ->getMock();
            $repository->expects(self::once())->method('createQueryBuilder')->willReturn($qb);

            $em
                ->expects(self::once())
                ->method('getRepository')
                ->willReturn($repository);
            $em->expects(self::once())->method('persist');
        } else {
            $em->expects(self::never())->method('getRepository');
            $em->expects(self::never())->method('persist');
        }

        return $em;
    }

    private function request(WorkspaceEntity $workspace, UserEntity $user): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user);
    }

    /**
     * @return array<string,mixed>
     */
    private function payload(object $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
