<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use Ai\Domain\Embedding\EmbeddingResponse;
use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\AiServiceInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Embedding;
use Ai\Domain\ValueObjects\EmbeddingMap;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Visibility;
use ArrayIterator;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use Tests\Support\InMemoryWorkFolderContactRepository;
use Tests\Support\InMemoryWorkFolderContextBlockRepository;
use Tests\Support\InMemoryWorkFolderItemRepository;
use Tests\Support\InMemoryWorkFolderLinkRepository;
use Tests\Support\InMemoryWorkFolderRepository;
use Tests\Support\InMemoryWorkFolderTaskRepository;
use WorkFolder\Application\Services\WorkFolderContextBlockExtractor;
use WorkFolder\Application\Services\WorkFolderContextBuilder;
use WorkFolder\Application\Services\WorkFolderContextIndexService;
use WorkFolder\Application\Services\WorkFolderContextPackBuilder;
use WorkFolder\Application\Services\WorkFolderContextRetrievalService;
use WorkFolder\Domain\Entities\WorkFolderContactEntity;
use WorkFolder\Domain\Entities\WorkFolderContextBlockEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class WorkFolderContextRetrievalIndexTest extends TestCase
{
    public function testExtractorCreatesTypedBlocksAndChunksLongEditorDocuments(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $client = (new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'ADS', $user))
            ->setSummary('Client assurance.')
            ->setClientPrimaryNeed('Structurer une charte graphique cohérente.');
        $project = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Charte graphique', $user))
            ->setParent($client)
            ->setSummary('Créer la charte du client.');
        $contact = (new WorkFolderContactEntity($client, 'Yves Sieni'))
            ->setEmail('yves@example.test')
            ->setIsPrimary(true);
        $note = (new WorkFolderItemEntity($project, WorkFolderItemType::NOTE, 'Brief projet', $user))
            ->setBody('Le client veut un rendu premium et sobre.');
        $document = Fixtures::document($workspace, $user, 'Document de travail');
        $document->setVisibility(Visibility::WORKSPACE);
        $document->setContent(new Content(str_repeat('Le passage important parle de logo, typographie et couleurs. ', 70)));
        $task = new WorkFolderTaskEntity($project, 'Préparer la charte', $document, $user);

        $attachedDocument = Fixtures::document($workspace, $user, 'Reference premium');
        $attachedDocument->setVisibility(Visibility::WORKSPACE);
        $attachedDocument->setContent(new Content('Reference objet lie a la tache avec style premium et cadrage cinematographique.'));
        $taskLink = (new WorkFolderLinkEntity($project, WorkFolderLinkType::LIBRARY_ITEM, $attachedDocument->getId(), $user))
            ->setTask($task)
            ->setTitle('Reference premium');

        $extractor = $this->extractor(
            (new InMemoryWorkFolderRepository())->add($client)->add($project),
            (new InMemoryWorkFolderItemRepository())->add($note),
            (new InMemoryWorkFolderLinkRepository())->add($taskLink),
            (new InMemoryWorkFolderContactRepository())->add($contact),
            (new InMemoryWorkFolderTaskRepository())->add($task),
            (new InMemoryLibraryItemRepository())->add($attachedDocument)
        );

        $blocks = $extractor->extract($project);
        $types = array_map(static fn($block): string => $block->sourceType, $blocks);

        self::assertContains('folder_profile', $types);
        self::assertContains('parent_folder_profile', $types);
        self::assertContains('folder_item', $types);
        self::assertContains('client_contact', $types);
        self::assertContains('project_task', $types);
        self::assertContains('task_attached_link', $types);
        self::assertContains('linked_library_item', $types);
        self::assertGreaterThan(1, count(array_filter(
            $types,
            static fn(string $type): bool => $type === 'task_editor_document'
        )));
    }

    public function testExtractorNeverIndexesPrivateLinkedLibraryContent(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Private-link guard',
            $owner
        );
        $document = Fixtures::document($workspace, $owner, 'Private strategy');
        $document->setVisibility(Visibility::PRIVATE);
        $document->setContent(new Content('PRIVATE-INDEX-PAYLOAD-MUST-NOT-LEAK'));
        $link = (new WorkFolderLinkEntity(
            $folder,
            WorkFolderLinkType::LIBRARY_ITEM,
            $document->getId(),
            $owner
        ))->setTitle('PRIVATE-LINK-TITLE-MUST-NOT-BE-INDEXED');

        $blocks = $this->extractor(
            (new InMemoryWorkFolderRepository())->add($folder),
            new InMemoryWorkFolderItemRepository(),
            (new InMemoryWorkFolderLinkRepository())->add($link),
            new InMemoryWorkFolderContactRepository(),
            new InMemoryWorkFolderTaskRepository(),
            (new InMemoryLibraryItemRepository())->add($document)
        )->extract($folder);

        $serialized = json_encode(array_map(
            static fn($block): array => [
                'type' => $block->sourceType,
                'title' => $block->title,
                'content' => $block->content,
            ],
            $blocks
        ), JSON_THROW_ON_ERROR);

        self::assertNotContains(
            'linked_library_item',
            array_column(json_decode($serialized, true, flags: JSON_THROW_ON_ERROR), 'type')
        );
        self::assertStringNotContainsString('Private strategy', $serialized);
        self::assertStringNotContainsString((string) $document->getId(), $serialized);
        self::assertStringNotContainsString('PRIVATE-LINK-TITLE-MUST-NOT-BE-INDEXED', $serialized);
        self::assertStringNotContainsString(
            'PRIVATE-INDEX-PAYLOAD-MUST-NOT-LEAK',
            $serialized
        );
    }

    public function testExtractorNeverIndexesPrivateTaskDocumentContent(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Private task guard',
            $owner
        );
        $document = Fixtures::document($workspace, $owner, 'PRIVATE-TASK-TITLE-MUST-NOT-LEAK');
        $document->setVisibility(Visibility::PRIVATE);
        $document->setContent(new Content('PRIVATE-TASK-CONTENT-MUST-NOT-BE-INDEXED'));
        $task = (new WorkFolderTaskEntity($folder, 'Visible project task', $document, $owner))
            ->setDescription('Visible task description.');

        $blocks = $this->extractor(
            (new InMemoryWorkFolderRepository())->add($folder),
            new InMemoryWorkFolderItemRepository(),
            new InMemoryWorkFolderLinkRepository(),
            new InMemoryWorkFolderContactRepository(),
            (new InMemoryWorkFolderTaskRepository())->add($task),
            new InMemoryLibraryItemRepository()
        )->extract($folder);

        $serialized = json_encode(array_map(
            static fn($block): array => [
                'type' => $block->sourceType,
                'title' => $block->title,
                'content' => $block->content,
                'metadata' => $block->metadata,
            ],
            $blocks
        ), JSON_THROW_ON_ERROR);
        $types = array_map(static fn($block): string => $block->sourceType, $blocks);
        $taskBlock = array_values(array_filter(
            $blocks,
            static fn($block): bool => $block->sourceType === 'project_task'
        ))[0];

        self::assertContains('project_task', $types);
        self::assertNotContains('task_editor_document', $types);
        self::assertNull($taskBlock->metadata['document_id']);
        self::assertStringNotContainsString('PRIVATE-TASK-TITLE-MUST-NOT-LEAK', $serialized);
        self::assertStringNotContainsString('PRIVATE-TASK-CONTENT-MUST-NOT-BE-INDEXED', $serialized);
    }

    public function testIndexSkipsUnchangedBlocksAndRemovesObsoleteBlocks(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Site web', $user);
        $item = (new WorkFolderItemEntity($folder, WorkFolderItemType::NOTE, 'Note active', $user))
            ->setBody('Une information utile.');

        $items = (new InMemoryWorkFolderItemRepository())->add($item);
        $repo = new InMemoryWorkFolderContextBlockRepository();
        $store = new FakeVectorStore();
        $factory = new FakeEmbeddingFactory();

        $service = new WorkFolderContextIndexService(
            $this->extractor(
                (new InMemoryWorkFolderRepository())->add($folder),
                $items,
                new InMemoryWorkFolderLinkRepository(),
                new InMemoryWorkFolderContactRepository(),
                new InMemoryWorkFolderTaskRepository(),
                new InMemoryLibraryItemRepository()
            ),
            $repo,
            $factory,
            $store
        );

        $first = $service->ensureIndexed($folder);
        $second = $service->ensureIndexed($folder);

        self::assertSame('created', $first->status);
        self::assertSame('fresh', $second->status);
        self::assertSame($first->changedCount, $factory->calls);

        $items->remove($item);
        $third = $service->ensureIndexed($folder);

        self::assertSame('updated', $third->status);
        self::assertGreaterThan(0, $third->removedCount);
        self::assertSame(1, $repo->filterByFolder($folder)->count());
    }

    public function testRetrievalUsesKeywordsIntentAndBudget(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'ADS refonte', $user);
        $repo = new InMemoryWorkFolderContextBlockRepository();
        $store = new FakeVectorStore();
        $factory = new FakeEmbeddingFactory();

        $contact = $this->block($folder, 'client_contact', 'contact-1', 'Contact principal', 'Yves Sieni est le contact principal. Email: yves@example.test', 0.9);
        $task = $this->block($folder, 'project_task', 'task-1', 'Préparer la proposition', 'La tâche prioritaire consiste à rédiger la proposition commerciale.', 0.8);
        $long = $this->block($folder, 'task_editor_document', 'doc-1', 'Document long', str_repeat('Contenu secondaire. ', 600), 0.6);
        $repo->add($contact)->add($task)->add($long);
        $store->upsert($contact->getId(), new Embedding(new EmbeddingMap(
            '[[work_folder_context_block_id:' . (string) $contact->getId() . ']] Contact principal',
            [1.0]
        )));

        $retrieval = new WorkFolderContextRetrievalService(
            $this->createFreshIndexService($folder, $repo, $factory, $store),
            $repo,
            new WorkFolderContextPackBuilder($this->contextBuilder($folder)),
            $factory,
            $store
        );

        $result = $retrieval->retrieve($folder, 'qui est le contact principal ?', 220);

        self::assertSame('fresh', $result->indexStatus);
        self::assertGreaterThanOrEqual(1, $result->returnedCount);
        self::assertSame('client_contact', $result->blocks[0]['type']);
        self::assertSame(500, $result->budgetTokens);
        self::assertGreaterThanOrEqual($result->returnedCount, $result->candidateCount);
    }

    public function testRetrievalNeverReturnsLegacySharePointBlocks(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Projet sensible', $user);
        $repo = new InMemoryWorkFolderContextBlockRepository();
        $store = new FakeVectorStore();
        $factory = new FakeEmbeddingFactory();

        $safe = $this->block($folder, 'folder_profile', 'profile-1', 'Projet', 'Contexte Avatawork autorisé.', 0.5);
        $sharePoint = $this->block(
            $folder,
            'sharepoint_import',
            'sp-1',
            'Document SharePoint privé',
            'SECRET-SHAREPOINT-NE-DOIT-JAMAIS-ETRE-RETOURNE',
            1.0,
        );
        $repo->add($safe)->add($sharePoint);

        $retrieval = new WorkFolderContextRetrievalService(
            $this->createFreshIndexService($folder, $repo, $factory, $store),
            $repo,
            new WorkFolderContextPackBuilder($this->contextBuilder($folder)),
            $factory,
            $store,
        );

        $result = $retrieval->retrieve($folder, 'document SharePoint privé', 1000);
        $serialized = json_encode($result->blocks, JSON_THROW_ON_ERROR);

        self::assertSame(1, $result->candidateCount);
        self::assertStringNotContainsString('sharepoint_import', $serialized);
        self::assertStringNotContainsString('SECRET-SHAREPOINT', $serialized);
    }

    private function extractor(
        InMemoryWorkFolderRepository $folders,
        InMemoryWorkFolderItemRepository $items,
        InMemoryWorkFolderLinkRepository $links,
        InMemoryWorkFolderContactRepository $contacts,
        InMemoryWorkFolderTaskRepository $tasks,
        InMemoryLibraryItemRepository $libraryItems
    ): WorkFolderContextBlockExtractor {
        return new WorkFolderContextBlockExtractor($folders, $items, $links, $contacts, $tasks, $libraryItems);
    }

    private function contextBuilder(WorkFolderEntity $folder): WorkFolderContextBuilder
    {
        $folders = (new InMemoryWorkFolderRepository())->add($folder);

        return new WorkFolderContextBuilder(
            $folders,
            new InMemoryWorkFolderItemRepository(),
            new InMemoryWorkFolderLinkRepository(),
            new InMemoryWorkFolderContactRepository(),
            new InMemoryWorkFolderTaskRepository(),
            new InMemoryLibraryItemRepository()
        );
    }

    private function createFreshIndexService(
        WorkFolderEntity $folder,
        InMemoryWorkFolderContextBlockRepository $repo,
        FakeEmbeddingFactory $factory,
        FakeVectorStore $store
    ): WorkFolderContextIndexService {
        return new class($repo, $factory, $store) extends WorkFolderContextIndexService {
            public function __construct(
                private InMemoryWorkFolderContextBlockRepository $repo,
                FakeEmbeddingFactory $factory,
                FakeVectorStore $store
            ) {
                $emptyFolders = new InMemoryWorkFolderRepository();
                parent::__construct(
                    new WorkFolderContextBlockExtractor(
                        $emptyFolders,
                        new InMemoryWorkFolderItemRepository(),
                        new InMemoryWorkFolderLinkRepository(),
                        new InMemoryWorkFolderContactRepository(),
                        new InMemoryWorkFolderTaskRepository(),
                        new InMemoryLibraryItemRepository()
                    ),
                    $repo,
                    $factory,
                    $store
                );
            }

            public function ensureIndexed(WorkFolderEntity $folder): \WorkFolder\Application\Services\WorkFolderContextIndexResult
            {
                return new \WorkFolder\Application\Services\WorkFolderContextIndexResult(
                    'fresh',
                    $this->repo->filterByFolder($folder)->count(),
                    0,
                    0,
                    new CreditCount(0)
                );
            }
        };
    }

    private function block(
        WorkFolderEntity $folder,
        string $type,
        string $sourceId,
        string $title,
        string $content,
        float $importance
    ): WorkFolderContextBlockEntity {
        return new WorkFolderContextBlockEntity(
            $folder->getWorkspace(),
            $folder,
            $type,
            $sourceId,
            (string) $folder->getId() . ':' . $type . ':' . $sourceId,
            $title,
            $content,
            ['source_id' => $sourceId],
            hash('sha256', $content),
            $importance
        );
    }
}

final class FakeEmbeddingFactory implements AiServiceFactoryInterface
{
    public int $calls = 0;

    public function create(string $name, Model $model): AiServiceInterface
    {
        return new class($this) implements EmbeddingServiceInterface {
            public function __construct(private FakeEmbeddingFactory $factory)
            {
            }

            public function supportsModel(Model $model): bool
            {
                return true;
            }

            public function getSupportedModels(): \Traversable
            {
                yield new Model('text-embedding-3-small');
            }

            public function generateEmbedding(Model $model, string $text): EmbeddingResponse
            {
                $this->factory->calls++;

                return new EmbeddingResponse(
                    new Embedding(new EmbeddingMap($text, [1.0])),
                    new CreditCount(0)
                );
            }
        };
    }

    public function list(string $name): \Traversable
    {
        return new ArrayIterator([]);
    }
}

final class FakeVectorStore implements VectorStoreInterface
{
    /** @var array<string,Embedding> */
    private array $vectors = [];

    public function isEnabled(): bool
    {
        return true;
    }

    public function getName(): string
    {
        return 'Fake';
    }

    public function upsert(Id $id, Embedding $embedding): void
    {
        $this->vectors[(string) $id] = $embedding;
    }

    public function exists(Id $id): bool
    {
        return isset($this->vectors[(string) $id]);
    }

    public function retrieve(Id $id): Embedding
    {
        return $this->vectors[(string) $id];
    }

    public function remove(Id $id): void
    {
        unset($this->vectors[(string) $id]);
    }

    public function search(array $vector, VectorSearchContextInterface $context, int $limit = 5): array
    {
        $results = [];
        foreach ($context->getDatasetIds() as $id) {
            $embedding = $this->vectors[(string) $id] ?? null;
            foreach ($embedding?->value ?? [] as $map) {
                $results[] = [
                    'content' => (string) ($map['content'] ?? ''),
                    'similarity' => 0.95,
                ];
            }
        }

        return array_slice($results, 0, $limit);
    }
}
