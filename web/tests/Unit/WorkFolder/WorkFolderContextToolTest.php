<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Ai\Application\Services\AiContextAccessService;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Infrastructure\Services\Tools\WorkFolderContext;
use Ai\Infrastructure\Services\Tools\EditorDocumentContext;
use Ai\Infrastructure\Services\Tools\EditorDocumentTaskContext;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Visibility;
use ArrayIterator;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use Tests\Support\InMemoryWorkFolderContactRepository;
use Tests\Support\InMemoryWorkFolderItemRepository;
use Tests\Support\InMemoryWorkFolderLinkRepository;
use Tests\Support\InMemoryWorkFolderRepository;
use Tests\Support\InMemoryWorkFolderTaskRepository;
use WorkFolder\Application\Services\WorkFolderContextBuilder;
use WorkFolder\Application\Services\WorkFolderContextPackBuilder;
use WorkFolder\Application\Services\WorkFolderContextRetrievalResult;
use WorkFolder\Application\Services\WorkFolderContextRetrievalService;
use WorkFolder\Domain\Entities\WorkFolderContactEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderItemRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

final class WorkFolderContextToolTest extends TestCase
{
    public function testToolReturnsSelectedProjectFolderContext(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $conversation->addMeta('work_folder_id', (string) $folder->getId());

        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders
            ->expects(self::once())
            ->method('ofId')
            ->willReturn($folder);

        $packBuilder = $this->createMock(WorkFolderContextPackBuilder::class);
        $packBuilder
            ->expects(self::once())
            ->method('compactContext')
            ->with($folder)
            ->willReturn([
                'folder' => [
                    'id' => (string) $folder->getId(),
                    'type' => 'project',
                    'name' => 'Website rebuild',
                    'summary' => 'Refresh the client site.',
                ],
                'items' => [
                    'count' => 1,
                    'items' => [],
                ],
                'client_context' => [
                    'company' => [
                        'name' => 'Acme',
                    ],
                ],
            ]);

        $retrieval = $this->createMock(WorkFolderContextRetrievalService::class);
        $retrieval
            ->expects(self::once())
            ->method('retrieve')
            ->with($folder, '', 5000)
            ->willReturn(new WorkFolderContextRetrievalResult(
                [[
                    'id' => 'work_folder:test',
                    'type' => 'folder_profile',
                    'title' => 'Website rebuild',
                    'content' => 'Refresh the client site.',
                    'score' => 0.8,
                ]],
                1,
                1,
                0,
                5000,
                'fresh',
                new CreditCount(0)
            ));

        $response = (new WorkFolderContext(
            $folders,
            $packBuilder,
            $retrieval,
            new AiContextAccessService(new LibraryItemReadPolicy()),
        ))->call(
            $conversation,
            $workspace,
            $user
        );

        $payload = json_decode($response->content, true);

        self::assertSame('0', $response->cost->value);
        self::assertSame((string) $folder->getId(), $payload['work_folder_id']);
        self::assertSame('Website rebuild', $payload['work_folder_name']);
        self::assertSame('Acme', $payload['context']['client_context']['company']['name']);
        self::assertSame('Website rebuild', $payload['relevant_context'][0]['title']);
        self::assertSame('work_folder_hybrid_index', $payload['retrieval']['strategy']);
        self::assertSame('fresh', $payload['retrieval']['index_status']);
    }

    public function testToolDoesNotRevealFolderWhenEnforcementEngineIsUnavailable(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'PRIVATE FOLDER NAME',
            $user,
        );
        $conversation->addMeta('work_folder_id', (string) $folder->getId());

        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->expects(self::once())->method('ofId')->willReturn($folder);
        $packBuilder = $this->createMock(WorkFolderContextPackBuilder::class);
        $packBuilder->expects(self::never())->method('compactContext');
        $retrieval = $this->createMock(WorkFolderContextRetrievalService::class);
        $retrieval->expects(self::never())->method('retrieve');
        $previousMode = $_ENV['ACCESS_POLICY_MODE'] ?? null;
        $_ENV['ACCESS_POLICY_MODE'] = 'enforce';

        try {
            $response = (new WorkFolderContext(
                $folders,
                $packBuilder,
                $retrieval,
                new AiContextAccessService(new LibraryItemReadPolicy()),
            ))->call($conversation, $workspace, $user);
        } finally {
            if ($previousMode === null) {
                unset($_ENV['ACCESS_POLICY_MODE']);
            } else {
                $_ENV['ACCESS_POLICY_MODE'] = $previousMode;
            }
        }

        $payload = json_decode($response->content, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('The linked work folder could not be found.', $payload['error']);
        self::assertStringNotContainsString('PRIVATE FOLDER NAME', $response->content);
        self::assertStringNotContainsString((string) $folder->getId(), $response->content);
    }

    public function testContextBuilderIncludesFolderMemory(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $item = new WorkFolderItemEntity($folder, WorkFolderItemType::NOTE, 'Homepage brief', $user);
        $item->setBody('Use the latest client positioning.');

        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->method('filterByParent')->with($folder)->willReturnSelf();
        $folders->method('setMaxResults')->willReturnSelf();
        $folders->method('getIterator')->willReturn(new ArrayIterator([]));
        $folders->method('count')->willReturn(0);

        $items = $this->createMock(WorkFolderItemRepositoryInterface::class);
        $items->method('filterByFolder')->with($folder)->willReturnSelf();
        $items->method('setMaxResults')->willReturnSelf();
        $items->method('getIterator')->willReturn(new ArrayIterator([$item]));
        $items->method('count')->willReturn(1);

        $links = $this->createMock(WorkFolderLinkRepositoryInterface::class);
        $links->method('filterByFolder')->with($folder)->willReturnSelf();
        $links->method('filterFolderLevel')->willReturnSelf();
        $links->method('filterTaskLevel')->willReturnSelf();
        $links->method('setMaxResults')->willReturnSelf();
        $links->method('recentFirst')->willReturn(new ArrayIterator([]));
        $links->method('getIterator')->willReturn(new ArrayIterator([]));
        $links->method('count')->willReturn(0);

        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('filterByFolder')->with($folder)->willReturnSelf();
        $tasks->method('open')->willReturnSelf();
        $tasks->method('setMaxResults')->willReturnSelf();
        $tasks->method('manualOrder')->willReturnSelf();
        $tasks->method('getIterator')->willReturn(new ArrayIterator([]));
        $tasks->method('count')->willReturn(0);

        $builder = new WorkFolderContextBuilder(
            $folders,
            $items,
            $links,
            new InMemoryWorkFolderContactRepository(),
            $tasks,
            new InMemoryLibraryItemRepository()
        );

        $context = $builder->build($folder);
        $blocks = $builder->relevantBlocks($folder);

        self::assertArrayNotHasKey('works', $context);
        self::assertSame(1, $context['items']['count']);
        self::assertSame('Homepage brief', $context['items']['items'][0]['title']);
        self::assertSame('work_folder_item', $blocks[1]['type']);
        self::assertSame('Homepage brief', $blocks[1]['title']);
    }

    public function testContextBuilderIncludesClientProjectAndTaskHierarchy(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $client = (new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'ADS', $user))
            ->setSummary('Client context.')
            ->setClientIndustry('Conseil')
            ->setClientWebsite('https://ads.example')
            ->setClientPrimaryNeed('Ship useful client work faster.');
        $project = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Site web', $user))
            ->setParent($client)
            ->setSummary('Projet de refonte.');
        $document = Fixtures::document($workspace, $user, 'Préparer la page d’accueil');
        $document->setVisibility(Visibility::WORKSPACE);
        $document->setContent(new Content('Document de travail avec les notes de brief et la structure de la future page.'));
        $task = (new WorkFolderTaskEntity($project, 'Préparer la page d’accueil', $document, $user))
            ->setDescription('Rédiger le premier brouillon.');
        $clientDocument = Fixtures::document($workspace, $user, 'Brief client permanent');
        $clientDocument->setVisibility(Visibility::WORKSPACE);
        $clientDocument->setContent(new Content('Ressource de référence client avec ton, contraintes et promesse stable.'));
        $clientLink = (new WorkFolderLinkEntity($client, WorkFolderLinkType::LIBRARY_ITEM, $clientDocument->getId(), $user))
            ->setTitle('Brief permanent');

        $folders = new InMemoryWorkFolderRepository();
        $folders->add($client)->add($project);

        $items = new InMemoryWorkFolderItemRepository();
        $links = (new InMemoryWorkFolderLinkRepository())->add($clientLink);
        $libraryItems = (new InMemoryLibraryItemRepository())->add($clientDocument);

        $tasks = new InMemoryWorkFolderTaskRepository();
        $tasks->add($task);

        $builder = new WorkFolderContextBuilder(
            $folders,
            $items,
            $links,
            new InMemoryWorkFolderContactRepository(),
            $tasks,
            $libraryItems
        );

        $projectContext = $builder->build($project);
        $clientContext = $builder->build($client);

        self::assertSame((string) $client->getId(), $projectContext['parent']['id']);
        self::assertSame('ADS', $projectContext['client_context']['company']['name']);
        self::assertSame(1, $projectContext['tasks']['count']);
        self::assertSame((string) $document->getId(), $projectContext['tasks']['items'][0]['document_id']);
        self::assertSame('Préparer la page d’accueil', $projectContext['tasks']['items'][0]['document_title']);
        self::assertStringContainsString('notes de brief', $projectContext['tasks']['items'][0]['document_excerpt']);
        self::assertSame('Préparer la page d’accueil', $projectContext['tasks']['items'][0]['title']);
        self::assertSame('ADS', $projectContext['parent_folder_context']['folder']['name']);
        self::assertSame(0, $projectContext['parent_folder_context']['items']['count']);
        self::assertSame('Brief permanent', $projectContext['parent_folder_context']['links']['items'][0]['title']);
        self::assertStringContainsString(
            'Ressource de référence client',
            $projectContext['parent_folder_context']['links']['items'][0]['content_excerpt']
        );
        self::assertSame(1, $clientContext['children']['count']);
        self::assertSame('Site web', $clientContext['children']['items'][0]['name']);
        self::assertSame(0, $clientContext['tasks']['count']);

        $projectBlocks = $builder->relevantBlocks($project);
        self::assertSame('work_folder_task', $projectBlocks[1]['type']);
        self::assertStringContainsString('Editor document excerpt:', $projectBlocks[1]['text']);
        self::assertStringContainsString('future page', $projectBlocks[1]['text']);
        self::assertContains('parent_work_folder_link', array_column($projectBlocks, 'type'));

        $clientProjectBlocks = array_values(array_filter(
            $builder->relevantBlocks($client),
            static fn(array $block): bool => $block['type'] === 'work_folder_child'
        ));
        self::assertCount(1, $clientProjectBlocks);
        self::assertSame('Site web', $clientProjectBlocks[0]['title']);
        self::assertStringContainsString('Summary: Projet de refonte.', $clientProjectBlocks[0]['text']);
    }

    public function testClientWorkFolderContextStripsLegacyCommercialSignals(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $client = (new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'ADS', $user))
            ->setSummary('Client knowledge context.')
            ->setClientIndustry('Conseil')
            ->setClientWebsite('https://ads.example')
            ->setClientPrimaryNeed('Ship useful client work faster.');
        $contact = (new WorkFolderContactEntity($client, 'Yves Sieni'))
            ->setIsPrimary(true);

        $folders = new InMemoryWorkFolderRepository();
        $folders->add($client);
        $contacts = (new InMemoryWorkFolderContactRepository())->add($contact);

        $items = $this->createMock(WorkFolderItemRepositoryInterface::class);
        $items->method('filterByFolder')->willReturnSelf();
        $items->method('setMaxResults')->willReturnSelf();
        $items->method('getIterator')->willReturn(new ArrayIterator([]));
        $items->method('count')->willReturn(0);

        $builder = new WorkFolderContextBuilder(
            $folders,
            $items,
            new InMemoryWorkFolderLinkRepository(),
            $contacts,
            new InMemoryWorkFolderTaskRepository(),
            new InMemoryLibraryItemRepository()
        );

        $context = $builder->build($client);

        self::assertSame('ADS', $context['client_context']['company']['name']);
        self::assertSame('Conseil', $context['client_context']['company']['industry']);
        self::assertSame('Ship useful client work faster.', $context['client_context']['company']['primary_need']);
        self::assertSame('Yves Sieni', $context['client_context']['contacts']['primary']['name']);
        self::assertArrayNotHasKey('health_score', $context['client_context']['company']);
        self::assertArrayNotHasKey('deals', $context['client_context']);
        self::assertArrayNotHasKey('activities', $context['client_context']);
        self::assertArrayNotHasKey('signals', $context['client_context']);
    }

    public function testClientContactsFeedRelevantWorkFolderContextBlocks(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $client = (new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'ADS', $user))
            ->setSummary('Client knowledge context.')
            ->setClientIndustry('Conseil');
        $contact = (new WorkFolderContactEntity($client, 'Yves Sieni'))
            ->setEmail('yves@example.com')
            ->setRole('Directeur')
            ->setIsPrimary(true)
            ->setNotes('Prefere les syntheses courtes.');

        $folders = new InMemoryWorkFolderRepository();
        $folders->add($client);
        $contacts = (new InMemoryWorkFolderContactRepository())->add($contact);

        $items = $this->createMock(WorkFolderItemRepositoryInterface::class);
        $items->method('filterByFolder')->willReturnSelf();
        $items->method('setMaxResults')->willReturnSelf();
        $items->method('getIterator')->willReturn(new ArrayIterator([]));
        $items->method('count')->willReturn(0);
        $builder = new WorkFolderContextBuilder(
            $folders,
            $items,
            new InMemoryWorkFolderLinkRepository(),
            $contacts,
            new InMemoryWorkFolderTaskRepository(),
            new InMemoryLibraryItemRepository()
        );

        $contactBlocks = array_values(array_filter(
            $builder->relevantBlocks($client),
            static fn(array $block): bool => $block['type'] === 'client_contact'
        ));

        self::assertCount(1, $contactBlocks);
        self::assertSame('Yves Sieni', $contactBlocks[0]['title']);
        self::assertStringContainsString('Role: Directeur', $contactBlocks[0]['text']);
        self::assertStringContainsString('Email: yves@example.com', $contactBlocks[0]['text']);
        self::assertStringContainsString('Primary contact: yes', $contactBlocks[0]['text']);
        self::assertStringContainsString('syntheses courtes', $contactBlocks[0]['text']);
    }

    public function testContextBuilderReturnsTaskAttachedObjects(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $document = Fixtures::document($workspace, $user, 'Prepare homepage copy');
        $task = new WorkFolderTaskEntity($folder, 'Prepare homepage copy', $document, $user);
        $linkedDocument = Fixtures::document($workspace, $user, 'Brand brief');
        $linkedDocument->setVisibility(Visibility::WORKSPACE);
        $link = new WorkFolderLinkEntity(
            $folder,
            WorkFolderLinkType::LIBRARY_ITEM,
            $linkedDocument->getId(),
            $user
        );
        $link->setTask($task)->setTitle('Brand brief');

        $links = $this->createMock(WorkFolderLinkRepositoryInterface::class);
        $links->expects(self::once())->method('filterByFolder')->with($folder)->willReturnSelf();
        $links->expects(self::once())->method('filterByTask')->with($task)->willReturnSelf();
        $links->expects(self::once())->method('setMaxResults')->willReturnSelf();
        $links->expects(self::once())->method('getIterator')->willReturn(new ArrayIterator([$link]));

        $builder = new WorkFolderContextBuilder(
            $this->createMock(WorkFolderRepositoryInterface::class),
            $this->createMock(WorkFolderItemRepositoryInterface::class),
            $links,
            new InMemoryWorkFolderContactRepository(),
            $this->createMock(WorkFolderTaskRepositoryInterface::class),
            (new InMemoryLibraryItemRepository())->add($linkedDocument)
        );

        $payload = $builder->taskLinksPayload($task);

        self::assertSame(1, $payload['count']);
        self::assertSame('Brand brief', $payload['items'][0]['title']);
        self::assertSame('library_item', $payload['items'][0]['type']);
    }

    public function testProjectContextSeparatesDirectLinksFromTaskAttachedObjects(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $project = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'ddddddd', $user);
        $taskDocument = Fixtures::document($workspace, $user, 'zzz');
        $task = new WorkFolderTaskEntity($project, 'zzz', $taskDocument, $user);
        $attachedDocument = Fixtures::document($workspace, $user, 'Techniques for Achieving Premium Cinematic Handheld Footage');
        $attachedDocument->setVisibility(Visibility::WORKSPACE);
        $attachedDocument->setContent(new Content('Reference document for premium cinematic handheld footage.'));
        $taskLink = (new WorkFolderLinkEntity($project, WorkFolderLinkType::LIBRARY_ITEM, $attachedDocument->getId(), $user))
            ->setTask($task)
            ->setTitle('Techniques for Achieving Premium Cinematic Handheld Footage');

        $builder = new WorkFolderContextBuilder(
            (new InMemoryWorkFolderRepository())->add($project),
            new InMemoryWorkFolderItemRepository(),
            (new InMemoryWorkFolderLinkRepository())->add($taskLink),
            new InMemoryWorkFolderContactRepository(),
            (new InMemoryWorkFolderTaskRepository())->add($task),
            (new InMemoryLibraryItemRepository())->add($attachedDocument)
        );

        $context = $builder->build($project);
        $compact = (new WorkFolderContextPackBuilder($builder))->compactContext($project);
        $taskLinkBlocks = array_values(array_filter(
            $builder->relevantBlocks($project),
            static fn(array $block): bool => $block['type'] === 'work_folder_task_link'
        ));

        self::assertSame(0, $context['links']['count']);
        self::assertSame(1, $context['task_attached_objects']['count']);
        self::assertSame('zzz', $context['task_attached_objects']['items'][0]['task']['title']);
        self::assertSame(
            'Techniques for Achieving Premium Cinematic Handheld Footage',
            $context['task_attached_objects']['items'][0]['resource_title']
        );
        self::assertSame(0, $compact['counts']['project_linked_objects']);
        self::assertSame(1, $compact['counts']['task_attached_objects']);
        self::assertSame(1, $compact['counts']['total_linked_objects']);
        self::assertCount(1, $taskLinkBlocks);
        self::assertStringContainsString('Task-attached Avatawork object', $taskLinkBlocks[0]['text']);
        self::assertStringContainsString('Attached to task: zzz', $taskLinkBlocks[0]['text']);
    }

    public function testTaskAttachedConversationFeedsTaskAiContext(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $document = Fixtures::document($workspace, $user, 'Prepare homepage copy');
        $task = new WorkFolderTaskEntity($folder, 'Prepare homepage copy', $document, $user);

        $conversation = Fixtures::conversation($workspace, $user);
        $conversation->setVisibility(Visibility::WORKSPACE);
        $userMessage = Fixtures::userMessage($conversation, $user, 'Le client veut une page plus directe.');
        $assistantMessage = Fixtures::assistantMessage($conversation, $userMessage);
        $assistantMessage->setContent(new Content('Proposer une structure courte avec preuve sociale.'));

        $link = (new WorkFolderLinkEntity($folder, WorkFolderLinkType::CONVERSATION, $conversation->getId(), $user))
            ->setTask($task)
            ->setTitle('Discussion brief');

        $links = $this->createMock(WorkFolderLinkRepositoryInterface::class);
        $links->expects(self::once())->method('filterByFolder')->with($folder)->willReturnSelf();
        $links->expects(self::once())->method('filterByTask')->with($task)->willReturnSelf();
        $links->expects(self::once())->method('setMaxResults')->willReturnSelf();
        $links->expects(self::once())->method('getIterator')->willReturn(new ArrayIterator([$link]));

        $libraryItems = new InMemoryLibraryItemRepository();
        $libraryItems->add($conversation);

        $builder = new WorkFolderContextBuilder(
            $this->createMock(WorkFolderRepositoryInterface::class),
            $this->createMock(WorkFolderItemRepositoryInterface::class),
            $links,
            new InMemoryWorkFolderContactRepository(),
            $this->createMock(WorkFolderTaskRepositoryInterface::class),
            $libraryItems
        );

        $payload = $builder->taskLinksPayload($task);

        self::assertSame(1, $payload['count']);
        self::assertSame('conversation', $payload['items'][0]['type']);
        self::assertSame('Preset test conversation', $payload['items'][0]['resource_title']);
        self::assertStringContainsString('Le client veut une page plus directe.', $payload['items'][0]['content_excerpt']);
        self::assertStringContainsString('Proposer une structure courte', $payload['items'][0]['content_excerpt']);
    }

    public function testLinkedLibraryDocumentFeedsWorkFolderAiContext(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $document = Fixtures::document($workspace, $user, 'Brand brief');
        $document->setVisibility(Visibility::WORKSPACE);
        $document->setContent(new Content('Use the short and direct Avatawork positioning in the homepage copy.'));
        $link = new WorkFolderLinkEntity($folder, WorkFolderLinkType::LIBRARY_ITEM, $document->getId(), $user);
        $link->setTitle('Brief');

        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->method('filterByParent')->with($folder)->willReturnSelf();
        $folders->method('setMaxResults')->willReturnSelf();
        $folders->method('getIterator')->willReturn(new ArrayIterator([]));
        $folders->method('count')->willReturn(0);

        $items = $this->createMock(WorkFolderItemRepositoryInterface::class);
        $items->method('filterByFolder')->with($folder)->willReturnSelf();
        $items->method('setMaxResults')->willReturnSelf();
        $items->method('getIterator')->willReturn(new ArrayIterator([]));
        $items->method('count')->willReturn(0);

        $links = $this->createMock(WorkFolderLinkRepositoryInterface::class);
        $links->method('filterByFolder')->with($folder)->willReturnSelf();
        $links->method('filterFolderLevel')->willReturnSelf();
        $links->method('filterTaskLevel')->willReturnSelf();
        $links->method('setMaxResults')->willReturnSelf();
        $links->method('recentFirst')->willReturn(new ArrayIterator([]));
        $links->method('getIterator')->willReturn(new ArrayIterator([$link]));
        $links->method('count')->willReturn(1);

        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('filterByFolder')->with($folder)->willReturnSelf();
        $tasks->method('open')->willReturnSelf();
        $tasks->method('setMaxResults')->willReturnSelf();
        $tasks->method('manualOrder')->willReturnSelf();
        $tasks->method('getIterator')->willReturn(new ArrayIterator([]));
        $tasks->method('count')->willReturn(0);

        $libraryItems = new InMemoryLibraryItemRepository();
        $libraryItems->add($document);

        $builder = new WorkFolderContextBuilder(
            $folders,
            $items,
            $links,
            new InMemoryWorkFolderContactRepository(),
            $tasks,
            $libraryItems
        );

        $context = $builder->build($folder);
        $blocks = $builder->relevantBlocks($folder);

        self::assertSame('Brand brief', $context['links']['items'][0]['resource_title']);
        self::assertStringContainsString(
            'short and direct Avatawork positioning',
            $context['links']['items'][0]['content_excerpt']
        );
        self::assertSame('work_folder_link', $blocks[1]['type']);
        self::assertStringContainsString('Content excerpt:', $blocks[1]['text']);
        self::assertStringContainsString('homepage copy', $blocks[1]['text']);
    }

    public function testPrivateLibraryDocumentIsAbsentFromSharedWorkFolderContext(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Website rebuild',
            $owner
        );
        $document = Fixtures::document($workspace, $owner, 'Secret acquisition');
        $document->setVisibility(Visibility::PRIVATE);
        $document->setContent(new Content('PRIVATE-CONTENT-MUST-NOT-REACH-CONTEXT'));
        $link = (new WorkFolderLinkEntity(
            $folder,
            WorkFolderLinkType::LIBRARY_ITEM,
            $document->getId(),
            $owner
        ))->setTitle('PRIVATE-LINK-TITLE-MUST-NOT-REACH-CONTEXT');

        $builder = new WorkFolderContextBuilder(
            (new InMemoryWorkFolderRepository())->add($folder),
            new InMemoryWorkFolderItemRepository(),
            (new InMemoryWorkFolderLinkRepository())->add($link),
            new InMemoryWorkFolderContactRepository(),
            new InMemoryWorkFolderTaskRepository(),
            (new InMemoryLibraryItemRepository())->add($document)
        );

        $context = $builder->build($folder);
        $serialized = json_encode(
            [$context, $builder->relevantBlocks($folder)],
            JSON_THROW_ON_ERROR
        );

        self::assertSame(0, $context['links']['count']);
        self::assertSame([], $context['links']['items']);
        self::assertStringNotContainsString((string) $document->getId(), $serialized);
        self::assertStringNotContainsString('PRIVATE-LINK-TITLE-MUST-NOT-REACH-CONTEXT', $serialized);
        self::assertStringNotContainsString('Secret acquisition', $serialized);
        self::assertStringNotContainsString(
            'PRIVATE-CONTENT-MUST-NOT-REACH-CONTEXT',
            $serialized
        );
    }

    public function testPrivateTaskDocumentIsAbsentFromSharedWorkFolderContext(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Website rebuild',
            $owner
        );
        $document = Fixtures::document($workspace, $owner, 'PRIVATE-TASK-TITLE-MUST-NOT-REACH-CONTEXT');
        $document->setVisibility(Visibility::PRIVATE);
        $document->setContent(new Content('PRIVATE-TASK-CONTENT-MUST-NOT-REACH-CONTEXT'));
        $task = (new WorkFolderTaskEntity($folder, 'Visible project task', $document, $owner))
            ->setDescription('Visible task description.');

        $builder = new WorkFolderContextBuilder(
            (new InMemoryWorkFolderRepository())->add($folder),
            new InMemoryWorkFolderItemRepository(),
            new InMemoryWorkFolderLinkRepository(),
            new InMemoryWorkFolderContactRepository(),
            (new InMemoryWorkFolderTaskRepository())->add($task),
            new InMemoryLibraryItemRepository()
        );

        $context = $builder->build($folder);
        $serialized = json_encode(
            [$context, $builder->relevantBlocks($folder)],
            JSON_THROW_ON_ERROR
        );
        $taskPayload = $context['tasks']['items'][0];

        self::assertNull($taskPayload['document_id']);
        self::assertNull($taskPayload['document_title']);
        self::assertNull($taskPayload['document_excerpt']);
        self::assertStringNotContainsString('PRIVATE-TASK-TITLE-MUST-NOT-REACH-CONTEXT', $serialized);
        self::assertStringNotContainsString('PRIVATE-TASK-CONTENT-MUST-NOT-REACH-CONTEXT', $serialized);
    }

    public function testEditorDocumentContextIncludesTaskAndFolderContext(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $document = Fixtures::document($workspace, $user, 'Prepare homepage copy');
        $task = new WorkFolderTaskEntity($folder, 'Prepare homepage copy', $document, $user);
        $document
            ->addMeta('work_folder_id', (string) $folder->getId())
            ->addMeta('work_folder_task_id', (string) $task->getId());
        $conversation->addMeta('editor_document_id', (string) $document->getId());

        $libraryItems = $this->createMock(LibraryItemRepositoryInterface::class);
        $libraryItems->expects(self::once())->method('ofId')->willReturn($document);

        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->expects(self::once())->method('ofId')->willReturn($task);

        $builder = $this->createMock(WorkFolderContextBuilder::class);
        $builder
            ->expects(self::once())
            ->method('taskLinksPayload')
            ->with($task, $user)
            ->willReturn([
                'count' => 1,
                'items' => [
                    [
                        'id' => 'link-1',
                        'type' => 'library_item',
                        'resource_id' => 'resource-1',
                        'title' => 'Brand brief',
                    ],
                ],
            ]);
        $builder
            ->expects(self::once())
            ->method('build')
            ->with($folder, $user)
            ->willReturn([
                'folder' => [
                    'id' => (string) $folder->getId(),
                    'type' => 'project',
                    'name' => 'Website rebuild',
                ],
            ]);

        $response = (new EditorDocumentContext(
            $libraryItems,
            new EditorDocumentTaskContext(
                $tasks,
                $builder,
                new AiContextAccessService(
                    new LibraryItemReadPolicy(),
                    enforceAccess: false,
                ),
            ),
        ))->call(
            $conversation,
            $workspace,
            $user
        );

        $payload = json_decode($response->content, true);

        self::assertSame((string) $task->getId(), $payload['work_folder_task']['id']);
        self::assertSame('Prepare homepage copy', $payload['work_folder_task']['title']);
        self::assertSame('Brand brief', $payload['work_folder_task']['attached_objects']['items'][0]['title']);
        self::assertSame('Website rebuild', $payload['work_folder_context']['folder']['name']);
    }

    public function testEditorDocumentContextDoesNotRevealAnUnreadableTaskFolder(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $viewer = new UserEntity(
            new Email('editor-context-viewer@example.test'),
            new FirstName('Editor'),
            new LastName('Viewer'),
        );
        $workspace->addUser($viewer);
        $viewer->setCurrentWorkspace($workspace);

        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'PRIVATE-FOLDER-MUST-NOT-LEAK',
            $owner,
        );
        $document = Fixtures::document($workspace, $owner, 'Shared document');
        $document->setVisibility(Visibility::WORKSPACE);
        $task = new WorkFolderTaskEntity(
            $folder,
            'PRIVATE-TASK-MUST-NOT-LEAK',
            $document,
            $owner,
        );
        $document->addMeta('work_folder_task_id', (string) $task->getId());
        $conversation = Fixtures::conversation($workspace, $viewer)
            ->addMeta('editor_document_id', (string) $document->getId());

        $libraryItems = $this->createMock(LibraryItemRepositoryInterface::class);
        $libraryItems->expects(self::once())->method('ofId')->willReturn($document);
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->expects(self::once())->method('ofId')->willReturn($task);
        $builder = $this->createMock(WorkFolderContextBuilder::class);
        $builder->expects(self::never())->method('taskLinksPayload');
        $builder->expects(self::never())->method('build');
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturn([]);

        $response = (new EditorDocumentContext(
            $libraryItems,
            new EditorDocumentTaskContext(
                $tasks,
                $builder,
                new AiContextAccessService(
                    new LibraryItemReadPolicy(),
                    new AccessDecisionService(
                        $grants,
                        new AccessResourceDescriptorFactory(),
                    ),
                ),
            ),
        ))->call($conversation, $workspace, $viewer);

        self::assertStringNotContainsString(
            'PRIVATE-FOLDER-MUST-NOT-LEAK',
            $response->content,
        );
        self::assertStringNotContainsString(
            'PRIVATE-TASK-MUST-NOT-LEAK',
            $response->content,
        );
        self::assertStringNotContainsString(
            (string) $folder->getId(),
            $response->content,
        );
        self::assertStringNotContainsString(
            (string) $task->getId(),
            $response->content,
        );
    }

    public function testEditorDocumentContextInstructionsMentionTaskDocumentInsertion(): void
    {
        $tool = new EditorDocumentContext(
            $this->createMock(LibraryItemRepositoryInterface::class),
            new EditorDocumentTaskContext(
                $this->createMock(WorkFolderTaskRepositoryInterface::class),
                $this->createMock(WorkFolderContextBuilder::class),
                new AiContextAccessService(
                    new LibraryItemReadPolicy(),
                    enforceAccess: false,
                ),
            ),
        );

        $instructions = $tool->getSystemInstructions();

        self::assertIsString($instructions);
        self::assertStringContainsString('work-folder task', $instructions);
        self::assertStringContainsString('add to the task document', $instructions);
        self::assertStringContainsString('insert it', $instructions);
    }
}
