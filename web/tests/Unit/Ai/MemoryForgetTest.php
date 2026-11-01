<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\Memory\MemoryCandidateStore;
use Ai\Application\Services\Memory\MemoryIndexService;
use Ai\Application\Services\Memory\MemoryVectorIndexService;
use Ai\Application\Services\Memory\MemoryRankingService;
use Ai\Application\Services\Memory\MemoryRetrievalService;
use Ai\Application\Services\Memory\MemorySemanticSearchService;
use Ai\Application\Services\Memory\MemoryWriteIndexingService;
use Ai\Application\Services\Memory\MemoryWriteService;
use Ai\Domain\Embedding\EmbeddingResponse;
use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Memory\MemoryText;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\AiServiceInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Embedding;
use Ai\Domain\ValueObjects\EmbeddingMap;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\Tools\ForgetMemory;
use ArrayIterator;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * forget_memory est destructeur et pilote par un modele. Ces tests verrouillent
 * ses deux garde-fous : suppression sur identifiant seul, et verification
 * systematique d'appartenance.
 */
final class MemoryForgetTest extends TestCase
{
    /** @var list<string> */
    private array $removedVectors = [];

    public function testDeletingByIdRemovesTheMemoryAndItsVector(): void
    {
        [$user, $workspace, $repo, $tool] = $this->harness();
        $memory = $this->memory($repo, $workspace, $user, 'Habite a Lyon.');
        $id = (string) $memory->getId()->getValue();

        $payload = $this->call($tool, $workspace, $user, ['id' => $id]);

        self::assertSame('forgotten', $payload['status']);
        self::assertSame($id, $payload['memory_id']);
        self::assertSame(0, $this->countMemories($repo));
        self::assertSame([$id], $this->removedVectors);
    }

    /**
     * Supprimer sur une correspondance floue serait silencieux et
     * irreversible : le modele doit revenir avec un identifiant.
     */
    public function testAQueryOnlyCallReturnsCandidatesAndDeletesNothing(): void
    {
        [$user, $workspace, $repo, $tool] = $this->harness();
        $this->memory($repo, $workspace, $user, 'Habite a Lyon.');
        $this->memory($repo, $workspace, $user, 'Allergique aux arachides.');

        $payload = $this->call($tool, $workspace, $user, ['query' => 'ou j habite']);

        self::assertSame('confirm_required', $payload['status']);
        self::assertNotEmpty($payload['candidates']);
        self::assertArrayHasKey('id', $payload['candidates'][0]);
        self::assertSame(2, $this->countMemories($repo), 'Rien ne doit avoir ete supprime.');
        self::assertSame([], $this->removedVectors);
    }

    public function testAnEmptyCallAsksForMoreWithoutDeleting(): void
    {
        [$user, $workspace, $repo, $tool] = $this->harness();
        $this->memory($repo, $workspace, $user, 'Habite a Lyon.');

        $payload = $this->call($tool, $workspace, $user, []);

        self::assertSame('confirm_required', $payload['status']);
        self::assertSame([], $payload['candidates']);
        self::assertSame(1, $this->countMemories($repo));
    }

    /**
     * Repondre « not_found » plutot que « interdit » : confirmer l'existence
     * revelerait un souvenir appartenant a quelqu'un d'autre.
     */
    public function testAnotherUsersMemoryIsReportedAsNotFoundAndSurvives(): void
    {
        [$user, $workspace, $repo, $tool] = $this->harness();
        [$intruder, $otherWorkspace] = Fixtures::userAndWorkspace();

        $memory = $this->memory($repo, $workspace, $user, 'Secret de l\'utilisateur A.');
        $id = (string) $memory->getId()->getValue();

        $payload = $this->call($tool, $otherWorkspace, $intruder, ['id' => $id]);

        self::assertSame('not_found', $payload['status']);
        self::assertArrayNotHasKey('memory_id', $payload);
        self::assertSame(1, $this->countMemories($repo));
        self::assertSame([], $this->removedVectors);
    }

    public function testAMalformedIdIsReportedAsNotFound(): void
    {
        [$user, $workspace, $repo, $tool] = $this->harness();
        $this->memory($repo, $workspace, $user, 'Habite a Lyon.');

        $payload = $this->call($tool, $workspace, $user, ['id' => 'pas-un-uuid']);

        self::assertSame('not_found', $payload['status']);
        self::assertSame(1, $this->countMemories($repo));
    }

    public function testAnUnknownIdIsReportedAsNotFound(): void
    {
        [$user, $workspace, $repo, $tool] = $this->harness();
        $this->memory($repo, $workspace, $user, 'Habite a Lyon.');

        $payload = $this->call(
            $tool,
            $workspace,
            $user,
            ['id' => (string) (new Id())->getValue()]
        );

        self::assertSame('not_found', $payload['status']);
        self::assertSame(1, $this->countMemories($repo));
    }

    // -- harnais ----------------------------------------------------------

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function call(
        ForgetMemory $tool,
        WorkspaceEntity $workspace,
        UserEntity $user,
        array $params,
    ): array {
        $conversation = Fixtures::conversation($workspace, $user);
        $response = $tool->call($conversation, $workspace, $user, null, $params);

        return (array) json_decode($response->content, true);
    }

    private function memory(
        InMemoryLibraryItemRepository $repo,
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $content,
    ): MemoryEntity {
        $memory = new MemoryEntity($workspace, $user, new Content($content));
        $memory->markIndexed();
        $repo->add($memory);

        return $memory;
    }

    private function countMemories(InMemoryLibraryItemRepository $repo): int
    {
        $count = 0;
        foreach ($repo as $item) {
            if ($item instanceof MemoryEntity) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return array{
     *     0: UserEntity,
     *     1: WorkspaceEntity,
     *     2: InMemoryLibraryItemRepository,
     *     3: ForgetMemory
     * }
     */
    private function harness(): array
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $repo = new InMemoryLibraryItemRepository();
        $this->removedVectors = [];

        $embeddings = new class implements EmbeddingServiceInterface {
            public function generateEmbedding(Model $model, string $text): EmbeddingResponse
            {
                return new EmbeddingResponse(
                    new Embedding(new EmbeddingMap($text, [0.1, 0.2, 0.3])),
                    new CreditCount(0)
                );
            }

            public function getSupportedModels(): Traversable
            {
                return new ArrayIterator([]);
            }

            public function supportsModel(Model $model): bool
            {
                return true;
            }
        };

        $factory = new class ($embeddings) implements AiServiceFactoryInterface {
            public function __construct(private EmbeddingServiceInterface $embeddings)
            {
            }

            public function create(string $name, Model $model): AiServiceInterface
            {
                return $this->embeddings;
            }

            public function list(string $name): Traversable
            {
                return new ArrayIterator([$this->embeddings]);
            }
        };

        $removed = &$this->removedVectors;
        $store = new class ($removed) implements VectorStoreInterface {
            public function __construct(private array &$removed)
            {
            }

            public function isEnabled(): bool
            {
                return true;
            }

            public function getName(): string
            {
                return 'test';
            }

            public function upsert(Id $id, Embedding $embedding): void
            {
            }

            public function exists(Id $id): bool
            {
                return true;
            }

            public function retrieve(Id $id): Embedding
            {
                return new Embedding();
            }

            public function remove(Id $id): void
            {
                $this->removed[] = (string) $id->getValue();
            }

            public function search(
                array $vector,
                VectorSearchContextInterface $context,
                int $limit = 5
            ): array {
                return [];
            }
        };

        $index = new MemoryIndexService(
            new MemoryCandidateStore($repo),
            new MemoryVectorIndexService($factory, $store),
        );
        $writer = new MemoryWriteService(
            $repo,
            new MemoryWriteIndexingService($index),
        );
        $retrieval = new MemoryRetrievalService(
            $index,
            new MemoryRankingService(new MemoryText()),
            new MemorySemanticSearchService($factory, $store),
        );

        return [$user, $workspace, $repo, new ForgetMemory($writer, $retrieval, null, true)];
    }
}
