<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\Memory\MemoryCandidateStore;
use Ai\Application\Services\Memory\MemoryIndexService;
use Ai\Application\Services\Memory\MemoryIndexResult;
use Ai\Application\Services\Memory\MemoryEmbeddingBillingService;
use Ai\Application\Services\Memory\MemoryEmbeddingBillingContext;
use Ai\Application\Services\Memory\MemoryRankingService;
use Ai\Application\Services\Memory\MemoryRetrievalResult;
use Ai\Application\Services\Memory\MemoryRetrievalService;
use Ai\Application\Services\Memory\MemorySemanticSearchService;
use Ai\Application\Services\Memory\MemorySaveResult;
use Ai\Application\Services\Memory\MemoryVectorIndexService;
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
use Ai\Infrastructure\Services\CostCalculator;
use ArrayIterator;
use Billing\Domain\Services\BillingService;
use Billing\Domain\Services\CreditReservationService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Le rappel est a deux etages, et l'etage bas doit rester strictement gratuit :
 * c'est ce qui rend l'injection automatique tenable pour la longue traine des
 * utilisateurs. Ces tests sont la garde de cette promesse.
 */
final class MemoryRetrievalTieringTest extends TestCase
{
    public function testBelowTheThresholdNothingIsEmbeddedAndEverythingIsReturned(): void
    {
        $harness = $this->harness(20);

        $result = $harness->retrieve('Ou est-ce que j\'habite exactement ?');

        self::assertSame(MemoryRetrievalResult::VERBATIM, $result->strategy);
        self::assertSame(20, $result->returnedCount(), 'Aucun souvenir ne doit etre laisse de cote.');
        self::assertSame(0.0, (float) $result->cost->value);
        self::assertSame(0, $harness->embeddingCalls, 'Zero appel au fournisseur en dessous du seuil.');
        self::assertSame(0, $harness->searchCalls, 'Zero recherche vectorielle en dessous du seuil.');
    }

    public function testAtTwentyOneMemoriesExactlyOneEmbeddingIsRequested(): void
    {
        $harness = $this->harness(21);

        $result = $harness->retrieve('Ou est-ce que j\'habite exactement ?');

        self::assertSame(MemoryRetrievalResult::HYBRID, $result->strategy);
        self::assertSame(21, $result->totalCount);
        self::assertSame(
            1,
            $harness->queryEmbeddingCalls,
            'Un seul embedding de la requete par tour, quoi qu\'il arrive.'
        );
    }

    /**
     * Un accuse de reception ne merite pas un aller-retour reseau.
     */
    public function testAShortAcknowledgementSkipsTheEmbedding(): void
    {
        foreach (['ok', 'merci', 'oui'] as $filler) {
            $harness = $this->harness(30);

            $result = $harness->retrieve($filler);

            self::assertSame(
                0,
                $harness->queryEmbeddingCalls,
                sprintf('« %s » ne doit declencher aucun embedding.', $filler)
            );
            self::assertSame(MemoryRetrievalResult::LEXICAL, $result->strategy);
        }
    }

    public function testTopNBoundsTheReturnedSetAboveTheThreshold(): void
    {
        $harness = $this->harness(40);

        $result = $harness->retrieve('Quelles sont mes preferences de reunion ?', 5);

        self::assertSame(40, $result->totalCount);
        self::assertLessThanOrEqual(5, $result->returnedCount());
    }

    /**
     * Epingler doit vouloir dire « toujours dans le contexte », sinon cela ne
     * veut rien dire.
     */
    public function testAPinnedMemoryIsReturnedEvenWithoutAnyMatch(): void
    {
        $harness = $this->harness(40);
        $harness->pinOldest('Allergique aux arachides.');

        $result = $harness->retrieve('Parle-moi de mes horaires de reunion', 3);

        $contents = array_map(
            static fn(MemoryEntity $memory): string => (string) $memory->getContent()->value,
            $result->memories
        );

        self::assertContains('Allergique aux arachides.', $contents);
    }

    /**
     * Une panne du fournisseur degrade le rappel, elle ne casse pas le tour.
     */
    public function testAFailingProviderFallsBackToLexicalRanking(): void
    {
        $harness = $this->harness(30, failEmbedding: true);

        $result = $harness->retrieve('Quelles sont mes preferences de reunion ?');

        self::assertSame(MemoryRetrievalResult::LEXICAL, $result->strategy);
        self::assertNotSame(0, $result->returnedCount(), 'Le rappel doit rester utile.');
    }

    public function testNoMemoriesCostsNothingAndReturnsNothing(): void
    {
        $harness = $this->harness(0);

        $result = $harness->retrieve('Qu\'est-ce que tu sais de moi ?');

        self::assertTrue($result->isEmpty());
        self::assertSame(0, $harness->embeddingCalls);
    }

    /**
     * L'exploitant peut abaisser le seuil ; l'etage 2 doit alors s'activer plus
     * tot.
     */
    public function testTheThresholdIsConfigurable(): void
    {
        $harness = $this->harness(6, threshold: 5);

        $result = $harness->retrieve('Quelles sont mes preferences de reunion ?');

        self::assertSame(MemoryRetrievalResult::HYBRID, $result->strategy);
    }

    public function testAutomaticRetrievalReservesAndSettlesEmbeddingCost(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $index = $this->memoryIndex(
            $this->indexedMemories($user, $workspace, 21)
        );
        $embedding = $this->createMock(EmbeddingServiceInterface::class);
        $embedding->expects(self::once())->method('generateEmbedding')->willReturn(
            new EmbeddingResponse(
                new Embedding(new EmbeddingMap('query', [0.1, 0.2])),
                new CreditCount(2),
            )
        );
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($embedding);
        $store = $this->createMock(VectorStoreInterface::class);
        $store->method('search')->willReturn([]);
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->expects(self::once())->method('reserve');
        $billing->expects(self::once())->method('release');
        $billing->expects(self::once())->method('consume')->with(
            $workspace,
            self::callback(
                static fn(CreditCount $cost): bool => (float) $cost->value === 2.0
            ),
            self::isInstanceOf(Model::class),
        );
        $service = new MemoryRetrievalService(
            $index,
            new MemoryRankingService(new MemoryText()),
            new MemorySemanticSearchService($factory, $store),
            $this->memoryBilling($billing),
        );

        $result = $service->retrieve(
            $user,
            $workspace,
            'Ou est-ce que je travaille actuellement ?',
        );

        self::assertSame(MemoryRetrievalResult::HYBRID, $result->strategy);
        self::assertSame(0.0, (float) $result->cost->value);
    }

    public function testInsufficientCreditFallsBackBeforeAutomaticEmbedding(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $index = $this->memoryIndex(
            $this->indexedMemories($user, $workspace, 21)
        );
        $embedding = $this->createMock(EmbeddingServiceInterface::class);
        $embedding->expects(self::never())->method('generateEmbedding');
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($embedding);
        $store = $this->createMock(VectorStoreInterface::class);
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->method('reserve')->willThrowException(
            new \Ai\Domain\Exceptions\InsufficientCreditsException()
        );
        $service = new MemoryRetrievalService(
            $index,
            new MemoryRankingService(new MemoryText()),
            new MemorySemanticSearchService($factory, $store),
            $this->memoryBilling($billing),
        );

        $result = $service->retrieve(
            $user,
            $workspace,
            'Ou est-ce que je travaille actuellement ?',
        );

        self::assertSame(MemoryRetrievalResult::LEXICAL, $result->strategy);
        self::assertNotEmpty($result->memories);
        self::assertSame(0.0, (float) $result->cost->value);
    }

    public function testAutomaticWritePersistsWithoutEmbeddingWhenCreditsFail(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $repository = new InMemoryLibraryItemRepository();
        $embedding = $this->createMock(EmbeddingServiceInterface::class);
        $embedding->expects(self::never())->method('generateEmbedding');
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');
        $store = $this->createMock(VectorStoreInterface::class);
        $store->expects(self::never())->method('upsert');
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->method('reserve')->willThrowException(
            new \Ai\Domain\Exceptions\InsufficientCreditsException(),
        );
        $index = new MemoryIndexService(
            new MemoryCandidateStore($repository),
            new MemoryVectorIndexService($factory, $store),
        );
        $writer = new MemoryWriteService(
            $repository,
            new MemoryWriteIndexingService(
                $index,
                $this->memoryBilling($billing),
            ),
        );

        $result = $writer->save(
            $user,
            $workspace,
            'Je prefere les reunions le matin.',
        );

        self::assertSame(MemorySaveResult::CREATED, $result->status);
        self::assertNotNull($result->memory);
        self::assertTrue($result->memory->needsIndexing());
    }

    public function testMemoryUpsertFailureReusesPaidEmbeddingOnRetry(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $memory = new MemoryEntity(
            $workspace,
            $user,
            new Content('Je prefere les reunions le matin.'),
        );
        $repository = new InMemoryLibraryItemRepository();
        $repository->add($memory);
        $embedding = $this->createMock(EmbeddingServiceInterface::class);
        $embedding->expects(self::once())
            ->method('generateEmbedding')
            ->willReturn(new EmbeddingResponse(
                new Embedding(new EmbeddingMap('memory', [0.2])),
                new CreditCount(2),
            ));
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::once())
            ->method('create')
            ->willReturn($embedding);
        $attempt = 0;
        $store = $this->createMock(VectorStoreInterface::class);
        $store->expects(self::exactly(2))
            ->method('upsert')
            ->willReturnCallback(
                static function () use (&$attempt): void {
                    $attempt++;
                    if ($attempt === 1) {
                        throw new RuntimeException('vector store down');
                    }
                },
            );
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->expects(self::once())->method('reserve');
        $billing->expects(self::once())->method('release');
        $billing->expects(self::once())->method('consume')->with(
            $workspace,
            self::callback(
                static fn(CreditCount $cost): bool =>
                    (float) $cost->value === 2.0,
            ),
            self::isInstanceOf(Model::class),
        );
        $executor = $this->memoryBilling($billing);
        $index = new MemoryIndexService(
            new MemoryCandidateStore($repository),
            new MemoryVectorIndexService($factory, $store),
        );

        try {
            $executor->indexMemory($memory, $index);
            self::fail('The first vector upsert must fail.');
        } catch (RuntimeException) {
        }
        self::assertTrue($memory->needsIndexing());

        $executor->indexMemory($memory, $index);

        self::assertFalse($memory->needsIndexing());
    }

    public function testByokMemoryUpsertRetryUsesZeroCostLedger(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $memory = new MemoryEntity(
            $workspace,
            $user,
            new Content('Je prefere les reunions le matin.'),
        );
        $repository = new InMemoryLibraryItemRepository();
        $repository->add($memory);
        $embedding = $this->createMock(EmbeddingServiceInterface::class);
        $embedding->expects(self::once())
            ->method('generateEmbedding')
            ->willReturn(new EmbeddingResponse(
                new Embedding(new EmbeddingMap('memory', [0.2])),
                new CreditCount(2),
            ));
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::once())
            ->method('create')
            ->willReturn($embedding);
        $attempt = 0;
        $store = $this->createMock(VectorStoreInterface::class);
        $store->expects(self::exactly(2))
            ->method('upsert')
            ->willReturnCallback(
                static function () use (&$attempt): void {
                    if ($attempt++ === 0) {
                        throw new RuntimeException('vector store down');
                    }
                },
            );
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(false);
        $billing->expects(self::never())->method('reserve');
        $billing->expects(self::never())->method('release');
        $billing->expects(self::never())->method('consume');
        $executor = $this->memoryBilling($billing);
        $index = new MemoryIndexService(
            new MemoryCandidateStore($repository),
            new MemoryVectorIndexService($factory, $store),
        );

        try {
            $executor->indexMemory($memory, $index);
            self::fail('The first vector upsert must fail.');
        } catch (RuntimeException) {
        }
        $executor->indexMemory($memory, $index);

        self::assertFalse($memory->needsIndexing());
    }

    public function testDisabledMemoryChargingStillUsesZeroCostLedger(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $memory = new MemoryEntity(
            $workspace,
            $user,
            new Content('Je prefere les reunions le matin.'),
        );
        $repository = new InMemoryLibraryItemRepository();
        $repository->add($memory);
        $embedding = $this->createMock(EmbeddingServiceInterface::class);
        $embedding->expects(self::once())
            ->method('generateEmbedding')
            ->willReturn(new EmbeddingResponse(
                new Embedding(new EmbeddingMap('memory', [0.2])),
                new CreditCount(2),
            ));
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::once())
            ->method('create')
            ->willReturn($embedding);
        $attempt = 0;
        $store = $this->createMock(VectorStoreInterface::class);
        $store->expects(self::exactly(2))
            ->method('upsert')
            ->willReturnCallback(
                static function () use (&$attempt): void {
                    if ($attempt++ === 0) {
                        throw new RuntimeException('vector store down');
                    }
                },
            );
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->expects(self::never())->method('reserve');
        $billing->expects(self::never())->method('release');
        $billing->expects(self::never())->method('consume');
        $executor = $this->memoryBilling($billing, false);
        $index = new MemoryIndexService(
            new MemoryCandidateStore($repository),
            new MemoryVectorIndexService($factory, $store),
        );

        try {
            $executor->indexMemory($memory, $index);
            self::fail('The first vector upsert must fail.');
        } catch (RuntimeException) {
        }
        $executor->indexMemory($memory, $index);

        self::assertFalse($memory->needsIndexing());
    }

    public function testSemanticSearchFailureKeepsProviderCostAndReusesQueryVector(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $memories = $this->indexedMemories($user, $workspace, 21);
        $index = $this->memoryIndex($memories);
        $embedding = $this->createMock(EmbeddingServiceInterface::class);
        $embedding->expects(self::once())
            ->method('generateEmbedding')
            ->willReturn(new EmbeddingResponse(
                new Embedding(new EmbeddingMap('query', [0.2])),
                new CreditCount(3),
            ));
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::once())
            ->method('create')
            ->willReturn($embedding);
        $searchAttempt = 0;
        $store = $this->createMock(VectorStoreInterface::class);
        $store->expects(self::exactly(2))
            ->method('search')
            ->willReturnCallback(
                static function () use (&$searchAttempt): array {
                    $searchAttempt++;
                    if ($searchAttempt === 1) {
                        throw new RuntimeException('search unavailable');
                    }

                    return [];
                },
            );
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->expects(self::once())->method('reserve');
        $billing->expects(self::once())->method('release');
        $billing->expects(self::once())->method('consume')->with(
            $workspace,
            self::callback(
                static fn(CreditCount $cost): bool =>
                    (float) $cost->value === 3.0,
            ),
            self::isInstanceOf(Model::class),
        );
        $service = new MemoryRetrievalService(
            $index,
            new MemoryRankingService(new MemoryText()),
            new MemorySemanticSearchService($factory, $store),
            $this->memoryBilling($billing),
        );
        $query = 'Ou est-ce que je travaille actuellement ?';

        $first = $service->retrieve($user, $workspace, $query);
        $second = $service->retrieve($user, $workspace, $query);

        self::assertSame(
            MemoryRetrievalResult::LEXICAL,
            $first->strategy,
        );
        self::assertSame(
            MemoryRetrievalResult::HYBRID,
            $second->strategy,
        );
    }

    public function testIdenticalSemanticQueriesReuseHourlyVectorCache(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $memories = $this->indexedMemories($user, $workspace, 21);
        $embedding = $this->createMock(EmbeddingServiceInterface::class);
        $embedding->expects(self::once())
            ->method('generateEmbedding')
            ->willReturn(new EmbeddingResponse(
                new Embedding(new EmbeddingMap('query', [0.2])),
                new CreditCount(3),
            ));
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::once())
            ->method('create')
            ->willReturn($embedding);
        $store = $this->createMock(VectorStoreInterface::class);
        $store->expects(self::exactly(2))
            ->method('search')
            ->willReturn([]);
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->expects(self::once())->method('reserve');
        $billing->expects(self::once())->method('release');
        $billing->expects(self::once())->method('consume')->with(
            $workspace,
            self::callback(
                static fn(CreditCount $cost): bool =>
                    (float) $cost->value === 3.0,
            ),
            self::isInstanceOf(Model::class),
        );
        $service = new MemoryRetrievalService(
            $this->memoryIndex($memories),
            new MemoryRankingService(new MemoryText()),
            new MemorySemanticSearchService($factory, $store),
            $this->memoryBilling($billing),
        );
        $query = 'Ou est-ce que je travaille actuellement ?';

        $first = $service->retrieve($user, $workspace, $query);
        $second = $service->retrieve($user, $workspace, $query);

        self::assertSame(
            MemoryRetrievalResult::HYBRID,
            $first->strategy,
        );
        self::assertSame(
            MemoryRetrievalResult::HYBRID,
            $second->strategy,
        );
    }

    /**
     * @return list<MemoryEntity>
     */
    private function indexedMemories(
        UserEntity $user,
        WorkspaceEntity $workspace,
        int $count,
    ): array {
        $memories = [];
        for ($index = 0; $index < $count; $index++) {
            $memory = new MemoryEntity(
                $workspace,
                $user,
                new Content('Contexte professionnel numero ' . $index),
            );
            $memory->markIndexed();
            $memories[] = $memory;
        }

        return $memories;
    }

    /**
     * @param list<MemoryEntity> $memories
     */
    private function memoryIndex(array $memories): MemoryIndexService
    {
        return new class ($memories) extends MemoryIndexService {
            /** @param list<MemoryEntity> $memories */
            public function __construct(private array $memories)
            {
            }

            public function candidates(
                UserEntity $user,
                WorkspaceEntity $workspace,
                ?int $limit = null,
            ): iterable {
                return $this->memories;
            }

            public function ensureIndexed(
                UserEntity $user,
                WorkspaceEntity $workspace,
                int $maxEmbeddings = self::DEFAULT_MAX_EMBEDDINGS,
            ): MemoryIndexResult {
                return MemoryIndexResult::empty();
            }
        };
    }

    private function reservationService(
        BillingService $billing,
    ): CreditReservationService {
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $connection->executeStatement(<<<'SQL'
CREATE TABLE credit_reservation (
 id BLOB PRIMARY KEY, workspace_id BLOB NOT NULL,
 correlation_id VARCHAR(64) NOT NULL, operation VARCHAR(128) NOT NULL,
 model VARCHAR(255) NOT NULL,
 estimated_credit_count NUMERIC(23,11) NOT NULL,
 actual_credit_count NUMERIC(23,11) NULL, status VARCHAR(16) NOT NULL,
 expiry_policy VARCHAR(32) NOT NULL DEFAULT 'release',
 request_fingerprint VARCHAR(64) NOT NULL, provider_result TEXT NULL,
 created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL,
 settled_at DATETIME NULL,
 UNIQUE (workspace_id, correlation_id, operation)
)
SQL);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        return new CreditReservationService($em, $billing);
    }

    private function memoryBilling(
        BillingService $billing,
        bool $chargeForDataUnits = true,
    ): MemoryEmbeddingBillingService {
        return new MemoryEmbeddingBillingService(
            new MemoryEmbeddingBillingContext(
                $this->reservationService($billing),
                new CostCalculator(
                    $this->createMock(ModelRegistry::class),
                    ['text-embedding-3-small' => 1],
                ),
                $chargeForDataUnits,
            ),
        );
    }

    private function harness(
        int $memoryCount,
        ?int $threshold = null,
        bool $failEmbedding = false,
    ): MemoryTieringHarness {
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(false);

        return new MemoryTieringHarness(
            $memoryCount,
            $threshold,
            $failEmbedding,
            $this->memoryBilling($billing),
        );
    }
}

/**
 * Harnais du test : compte chaque appel fournisseur, ce qui est le seul moyen
 * de prouver que l'etage bas ne coute rien.
 */
final class MemoryTieringHarness
{
    public int $embeddingCalls = 0;
    public int $queryEmbeddingCalls = 0;
    public int $searchCalls = 0;

    private UserEntity $user;
    private WorkspaceEntity $workspace;
    private InMemoryLibraryItemRepository $repo;
    private MemoryRetrievalService $service;

    /** @var list<MemoryEntity> */
    private array $memories = [];

    public function __construct(
        int $memoryCount,
        ?int $threshold,
        bool $failEmbedding,
        MemoryEmbeddingBillingService $billing,
    ) {
        [$this->user, $this->workspace] = Fixtures::userAndWorkspace();
        $this->repo = new InMemoryLibraryItemRepository();

        foreach ($this->sentences($memoryCount) as $sentence) {
            $memory = new MemoryEntity(
                $this->workspace,
                $this->user,
                new Content($sentence)
            );
            // Deja indexes : ensureIndexed() ne doit pas polluer le compteur.
            $memory->markIndexed();

            $this->repo->add($memory);
            $this->memories[] = $memory;
        }

        $harness = $this;

        $embeddings = new class ($harness, $failEmbedding) implements EmbeddingServiceInterface {
            public function __construct(
                private MemoryTieringHarness $harness,
                private bool $fail,
            ) {
            }

            public function generateEmbedding(Model $model, string $text): EmbeddingResponse
            {
                $this->harness->embeddingCalls++;
                $this->harness->queryEmbeddingCalls++;

                if ($this->fail) {
                    throw new RuntimeException('provider down');
                }

                return new EmbeddingResponse(
                    new Embedding(new EmbeddingMap($text, [0.1, 0.2, 0.3])),
                    new CreditCount(1)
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

        $store = new class ($harness) implements VectorStoreInterface {
            public function __construct(private MemoryTieringHarness $harness)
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
            }

            public function search(
                array $vector,
                VectorSearchContextInterface $context,
                int $limit = 5
            ): array {
                $this->harness->searchCalls++;

                return [];
            }
        };

        $index = new MemoryIndexService(
            new MemoryCandidateStore($this->repo),
            new MemoryVectorIndexService($factory, $store),
        );

        $this->service = new MemoryRetrievalService(
            $index,
            new MemoryRankingService(new MemoryText()),
            new MemorySemanticSearchService($factory, $store),
            $billing,
            verbatimThreshold: $threshold,
        );
    }

    public function retrieve(string $query, int $topN = 8): MemoryRetrievalResult
    {
        return $this->service->retrieve($this->user, $this->workspace, $query, $topN);
    }

    public function pinOldest(string $content): void
    {
        $memory = new MemoryEntity($this->workspace, $this->user, new Content($content));
        $memory->markIndexed();
        $memory->pin();
        $this->repo->add($memory);
    }

    /**
     * @return list<string>
     */
    private function sentences(int $count): array
    {
        $sentences = [];
        for ($i = 0; $i < $count; $i++) {
            $sentences[] = sprintf('Fait numero %d sur le contexte professionnel.', $i);
        }

        return $sentences;
    }
}
