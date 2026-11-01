<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\Memory\MemoryCandidateStore;
use Ai\Application\Services\Memory\MemoryIndexService;
use Ai\Application\Services\Memory\MemoryVectorIndexService;
use Ai\Application\Services\Memory\MemoryQuotaService;
use Ai\Application\Services\Memory\MemorySaveResult;
use Ai\Application\Services\Memory\MemoryUsage;
use Ai\Application\Services\Memory\MemoryWriteIndexingService;
use Ai\Application\Services\Memory\MemoryWriteService;
use Ai\Domain\Embedding\EmbeddingResponse;
use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\AiServiceInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Embedding;
use Ai\Domain\ValueObjects\EmbeddingMap;
use Ai\Domain\ValueObjects\Model;
use ArrayIterator;
use Billing\Domain\Entities\PlanSnapshotEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\PlanConfig\MemoryConfig;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Shared\Domain\ValueObjects\Id;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Au plafond, l'enregistrement REFUSE et le dit. Il n'evince rien
 * silencieusement : oublier sans le dire est la trahison de confiance que ce
 * chantier existe pour eliminer.
 */
final class MemoryQuotaTest extends TestCase
{
    public function testAtTheCapCreationIsRefusedAndNothingIsWritten(): void
    {
        [$user, $workspace, $repo, $service] = $this->harness(cap: 2);

        $service->save($user, $workspace, 'Allergique aux arachides.');
        $service->save($user, $workspace, 'Prefere les reunions le matin.');

        $refused = $service->save($user, $workspace, 'Travaille dans le conseil.');

        self::assertSame(MemorySaveResult::QUOTA_REACHED, $refused->status);
        self::assertNull($refused->memory);
        self::assertNotNull($refused->usage);
        self::assertTrue($refused->usage->isFull());
        self::assertSame(2, $this->countMemories($repo));
    }

    /**
     * Se corriger ne doit jamais etre bloque par le plafond : une reformulation
     * n'ajoute pas de souvenir.
     */
    public function testAtTheCapARestatementStillUpdatesInPlace(): void
    {
        [$user, $workspace, $repo, $service] = $this->harness(cap: 2);

        $service->save(
            $user,
            $workspace,
            'Utilisateur travaille comme directeur artistique dans une agence.'
        );
        $service->save($user, $workspace, 'Prefere les reunions le matin.');

        $updated = $service->save(
            $user,
            $workspace,
            'Utilisateur travaille comme directeur artistique dans une agence parisienne.'
        );

        self::assertSame(MemorySaveResult::UPDATED, $updated->status);
        self::assertSame(2, $this->countMemories($repo));
    }

    /**
     * Un remplacement libere une place avant de la reprendre : il doit passer.
     */
    public function testAtTheCapAReplacementSucceeds(): void
    {
        [$user, $workspace, $repo, $service] = $this->harness(cap: 2);

        $lyon = $service->save($user, $workspace, 'Habite a Lyon.');
        $service->save($user, $workspace, 'Prefere les reunions le matin.');

        $paris = $service->save(
            $user,
            $workspace,
            'Habite a Paris.',
            [(string) $lyon->memory->getId()->getValue()]
        );

        self::assertSame(MemorySaveResult::CREATED, $paris->status);
        self::assertSame(2, $this->countMemories($repo));
    }

    public function testUsageReportsFillLevel(): void
    {
        [$user, $workspace, $repo, $service] = $this->harness(cap: 4);
        $quota = new MemoryQuotaService($repo);

        $service->save($user, $workspace, 'Allergique aux arachides.');

        $usage = $quota->usageFor($user, $workspace);

        self::assertSame(1, $usage->used);
        self::assertSame(4, $usage->limit);
        self::assertSame(25.0, $usage->percent());
        self::assertFalse($usage->isFull());
        self::assertSame(3, $usage->remaining());
    }

    public function testUsageSerializesForTheScreen(): void
    {
        $payload = (new MemoryUsage(150, 200))->jsonSerialize();

        self::assertSame(150, $payload['used']);
        self::assertSame(75.0, $payload['percent']);
        self::assertFalse($payload['is_full']);
    }

    // -- config du forfait ------------------------------------------------

    /**
     * An older plan keeps its explicit memory entitlement, but never acquires
     * automatic writes merely because the new key did not exist yet.
     */
    public function testAPlanWithoutTheMemorySectionInheritsItsToolsFlag(): void
    {
        $enabled = new PlanConfig(['tools' => ['memory' => true]]);
        $disabled = new PlanConfig(['tools' => ['memory' => false]]);

        self::assertTrue($enabled->memory->isEnabled);
        self::assertFalse($disabled->memory->isEnabled);
        self::assertSame(200, $enabled->memory->maxMemoriesPerUser);
        self::assertFalse($enabled->memory->autoSaveEnabled);
    }

    public function testAutoSaveDefaultsAreFailClosedAtEveryLayer(): void
    {
        $repo = new InMemoryLibraryItemRepository();
        $quota = new MemoryQuotaService($repo);
        [, $workspace] = Fixtures::userAndWorkspace();

        self::assertFalse((new MemoryConfig())->autoSaveEnabled);
        self::assertFalse((new PlanConfig())->memory->autoSaveEnabled);
        self::assertFalse($quota->isAutoSaveEnabled(null));
        self::assertFalse($quota->isAutoSaveEnabled($workspace));
    }

    public function testAutoSaveRequiresAnExplicitPlanChoice(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $plan = $this->createMock(PlanSnapshotEntity::class);
        $plan->method('getConfig')->willReturn(new PlanConfig([
            'tools' => ['memory' => true],
            'memory' => [
                'is_enabled' => true,
                'auto_save_enabled' => true,
            ],
        ]));
        $subscription = $this->createMock(SubscriptionEntity::class);
        $subscription->method('getPlan')->willReturn($plan);
        $property = new ReflectionProperty($workspace, 'subscription');
        $property->setAccessible(true);
        $property->setValue($workspace, $subscription);

        self::assertTrue(
            (new MemoryQuotaService(new InMemoryLibraryItemRepository()))
                ->isAutoSaveEnabled($workspace),
        );

        [, $workspaceWithoutTool] = Fixtures::userAndWorkspace();
        $disabledPlan = $this->createMock(PlanSnapshotEntity::class);
        $disabledPlan->method('getConfig')->willReturn(new PlanConfig([
            'tools' => ['memory' => false],
            'memory' => [
                'is_enabled' => true,
                'auto_save_enabled' => true,
            ],
        ]));
        $disabledSubscription = $this->createMock(SubscriptionEntity::class);
        $disabledSubscription->method('getPlan')->willReturn($disabledPlan);
        $property->setValue($workspaceWithoutTool, $disabledSubscription);

        self::assertFalse(
            (new MemoryQuotaService(new InMemoryLibraryItemRepository()))
                ->isAutoSaveEnabled($workspaceWithoutTool),
        );
    }

    public function testTheCapIsClampedToWhatRetrievalCanActuallyReach(): void
    {
        $tooHigh = new PlanConfig(['memory' => ['max_memories_per_user' => 5000]]);
        $tooLow = new PlanConfig(['memory' => ['max_memories_per_user' => 0]]);

        self::assertSame(MemoryConfig::HARD_CAP, $tooHigh->memory->cap());
        self::assertSame(1, $tooLow->memory->cap());
    }

    public function testTheConfigRoundTripsThroughSerialization(): void
    {
        $original = new PlanConfig([
            'memory' => [
                'is_enabled' => true,
                'max_memories_per_user' => 42,
                'auto_save_enabled' => false,
            ],
        ]);

        $reloaded = new PlanConfig(
            json_decode((string) json_encode($original), true)
        );

        self::assertTrue($reloaded->memory->isEnabled);
        self::assertSame(42, $reloaded->memory->maxMemoriesPerUser);
        self::assertFalse($reloaded->memory->autoSaveEnabled);
    }

    // -- harnais ----------------------------------------------------------

    /**
     * @return array{
     *     0: UserEntity,
     *     1: WorkspaceEntity,
     *     2: InMemoryLibraryItemRepository,
     *     3: MemoryWriteService
     * }
     */
    private function harness(int $cap): array
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $repo = new InMemoryLibraryItemRepository();

        $plan = $this->createMock(PlanSnapshotEntity::class);
        $plan->method('getConfig')->willReturn(new PlanConfig([
            'tools' => ['memory' => true],
            'memory' => ['max_memories_per_user' => $cap],
        ]));

        $subscription = $this->createMock(SubscriptionEntity::class);
        $subscription->method('getPlan')->willReturn($plan);

        $property = new ReflectionProperty($workspace, 'subscription');
        $property->setAccessible(true);
        $property->setValue($workspace, $subscription);

        $embeddings = new class implements EmbeddingServiceInterface {
            public function generateEmbedding(Model $model, string $text): EmbeddingResponse
            {
                return new EmbeddingResponse(
                    new Embedding(new EmbeddingMap($text, [0.1, 0.2])),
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

        $store = new class implements VectorStoreInterface {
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
                return [];
            }
        };

        $index = new MemoryIndexService(
            new MemoryCandidateStore($repo),
            new MemoryVectorIndexService($factory, $store),
        );
        $quota = new MemoryQuotaService($repo);

        return [
            $user,
            $workspace,
            $repo,
            new MemoryWriteService(
                $repo,
                new MemoryWriteIndexingService($index),
                $quota,
            ),
        ];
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
}
