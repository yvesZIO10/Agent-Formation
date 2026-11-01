<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\WebIngestionBillingService;
use Ai\Application\Services\WebIngestionCrawlService;
use Ai\Application\Services\WebIngestionCrawlLaunchService;
use Ai\Application\Services\WebIngestionCrawlRequestService;
use Ai\Application\Services\WebIngestionEmbeddingService;
use Ai\Application\Services\WebIngestionEmbeddingResultService;
use Ai\Application\Services\WebIngestionImportService;
use Ai\Application\Services\WebIngestionOperationService;
use Ai\Application\Services\WebIngestionPageService;
use Ai\Application\Services\WebIngestionPreviewService;
use Ai\Application\Services\WebIngestionPreviewReservationService;
use Ai\Application\Services\WebIngestionScrapeService;
use Ai\Application\Services\WebIngestionService;
use Ai\Application\Services\WebIngestionSourceService;
use Ai\Application\Services\WebIngestionSyncLeaseService;
use Ai\Domain\Entities\WebMonitorEntity;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Repositories\WebMonitorRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Infrastructure\Listeners\CheckWebMonitors;
use Ai\Infrastructure\Services\CostCalculator;
use Shared\Infrastructure\Services\ModelRegistry;
use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use ArrayIterator;
use Billing\Domain\Services\BillingService;
use Billing\Domain\Services\CreditReservationService;
use Billing\Domain\ValueObjects\CreditCount;
use Cron\Domain\Events\CronEvent;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Dataset\Domain\ValueObjects\Scope;
use Dataset\Domain\ValueObjects\SortParameter;
use Dataset\Domain\ValueObjects\Type;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Iterator;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryWorkFolderLinkRepository;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

require_once __DIR__ . '/RecordingWebResearchProvider.php';

final class WebMonitorCronTest extends TestCase
{
    public function testCronUpdatesMonitorHashSummaryAndFlushes(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $monitor = new WebMonitorEntity($workspace, $user, 'https://example.com/watch');
        $provider = new RecordingWebResearchProvider(
            scrapeResponse: new WebResearchResponse([
                'success' => true,
                'data' => ['summary' => 'New page summary'],
                'creditsUsed' => 4,
            ], creditsUsed: 4)
        );

        $repo = new class ($monitor) implements WebMonitorRepositoryInterface {
            public bool $flushed = false;

            public function __construct(private WebMonitorEntity $monitor)
            {
            }
            public function add(WebMonitorEntity $monitor): static
            {
                return $this;
            }
            public function remove(WebMonitorEntity $monitor): static
            {
                return $this;
            }
            public function ofId(Id $id): WebMonitorEntity
            {
                return $this->monitor;
            }
            public function dueActive(int $limit = 20): Iterator
            {
                yield $this->monitor;
            }
            public function filterByFolder(WorkFolderEntity $folder): static
            {
                return $this;
            }
            public function getIterator(): Iterator
            {
                yield $this->monitor;
            }
            public function slice(int $start, int $size = 20): static
            {
                return $this;
            }
            public function count(): int
            {
                return 1;
            }
            public function flush(): void
            {
                $this->flushed = true;
            }
            public function setMaxResults(\Shared\Domain\ValueObjects\MaxResults $maxResults): static
            {
                return $this;
            }
        };

        $ingestion = $this->ingestion(
            $provider,
            new WebMonitorCronDataUnitRepository(),
            new InMemoryWorkFolderLinkRepository(),
        );
        (new CheckWebMonitors(
            $repo,
            $provider,
            $ingestion,
        ))(new CronEvent());

        self::assertTrue($repo->flushed);
        self::assertSame(hash('sha256', 'New page summary'), $monitor->getLastHash());
        self::assertSame('New page summary', $monitor->getLastSummary());
        self::assertSame(WebMonitorEntity::STATUS_ACTIVE, $monitor->getStatus());
    }

    public function testCronCreatesFolderSourceWhenTrackedPageChanges(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Research', $user);
        $monitor = new WebMonitorEntity(
            $workspace,
            $user,
            'https://example.com/watch',
            frequencyMinutes: 60,
            folder: $folder
        );
        $monitor->markChecked('previous-hash', 'Previous summary');

        $provider = new RecordingWebResearchProvider(
            scrapeResponse: new WebResearchResponse([
                'success' => true,
                'data' => [
                    'summary' => '',
                    'metadata' => ['title' => 'Changed page'],
                ],
                'creditsUsed' => 2,
            ], creditsUsed: 2)
        );

        $links = new InMemoryWorkFolderLinkRepository();
        $dataUnits = new WebMonitorCronDataUnitRepository();
        $urlGuard = new WebResearchUrlGuard();
        $creditBilling = $this->createMock(BillingService::class);
        $creditBilling->method('isBillable')->willReturn(false);
        $reservations = $this->reservationService($creditBilling);
        $billing = new WebIngestionBillingService(
            $provider,
            new CostCalculator(
                $this->createMock(ModelRegistry::class),
                ['web_research' => 0],
            ),
            $reservations,
            chargeForDataUnits: false,
        );
        $operations = new WebIngestionOperationService(
            $reservations,
        );
        $sources = new WebIngestionSourceService($dataUnits, $links);
        $pages = new WebIngestionPageService(
            $urlGuard,
            $sources,
            new WebIngestionEmbeddingService(
                $this->createMock(AiServiceFactoryInterface::class),
                new WebIngestionEmbeddingResultService(
                    $this->createMock(VectorStoreInterface::class),
                ),
                $billing,
                $operations,
            ),
        );
        $scrapes = new WebIngestionScrapeService(
            $provider,
            $urlGuard,
            $billing,
            $operations,
        );
        $imports = new WebIngestionImportService(
            $scrapes,
            $pages,
            $sources,
        );
        $preview = new WebIngestionPreviewService(
            $provider,
            $urlGuard,
            new WebIngestionPreviewReservationService(
                $billing,
                $operations,
            ),
        );
        $requests = new WebIngestionCrawlRequestService(
            $provider,
            $urlGuard,
            $billing,
            $operations,
        );
        $launch = new WebIngestionCrawlLaunchService(
            $provider,
            $billing,
            $operations,
            $requests,
        );
        $crawls = new WebIngestionCrawlService(
            $provider,
            $billing,
            $launch,
            new WebIngestionSyncLeaseService(),
            $imports,
        );
        $ingestion = new WebIngestionService(
            $preview,
            $imports,
            $crawls,
            $scrapes,
        );

        $repo = new class ($monitor) implements WebMonitorRepositoryInterface {
            public function __construct(private WebMonitorEntity $monitor)
            {
            }
            public function add(WebMonitorEntity $monitor): static
            {
                return $this;
            }
            public function remove(WebMonitorEntity $monitor): static
            {
                return $this;
            }
            public function ofId(Id $id): WebMonitorEntity
            {
                return $this->monitor;
            }
            public function dueActive(int $limit = 20): Iterator
            {
                yield $this->monitor;
            }
            public function filterByFolder(WorkFolderEntity $folder): static
            {
                return $this;
            }
            public function getIterator(): Iterator
            {
                yield $this->monitor;
            }
            public function slice(int $start, int $size = 20): static
            {
                return $this;
            }
            public function count(): int
            {
                return 1;
            }
            public function flush(): void
            {
            }
            public function setMaxResults(MaxResults $maxResults): static
            {
                return $this;
            }
        };

        (new CheckWebMonitors($repo, $provider, $ingestion))(new CronEvent());

        self::assertSame(1, $links->count());
        self::assertSame(1, $dataUnits->count());

        $link = iterator_to_array($links->getIterator(), false)[0];
        self::assertSame('web_monitor', $link->getMetadata()['origin']);
        self::assertSame((string) $monitor->getId(), $link->getMetadata()['monitor_id']);
    }

    public function testCronDoesNotScrapeWhenCreditsCannotBeReserved(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $monitor = new WebMonitorEntity(
            $workspace,
            $user,
            'https://example.com/watch',
        );
        $provider = new RecordingWebResearchProvider();
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->method('reserve')->willThrowException(
            new InsufficientCreditsException(),
        );
        $repository = new SingleWebMonitorRepository($monitor);
        $ingestion = $this->ingestion(
            $provider,
            new WebMonitorCronDataUnitRepository(),
            new InMemoryWorkFolderLinkRepository(),
            $this->reservationService($billing),
            true,
        );

        (new CheckWebMonitors(
            $repository,
            $provider,
            $ingestion,
        ))(new CronEvent());

        self::assertCount(0, $provider->scrapePayloads);
        self::assertSame(
            WebMonitorEntity::STATUS_FAILED,
            $monitor->getStatus(),
        );
        self::assertSame(
            'insufficient_credits',
            $monitor->getMetadata()['last_error'],
        );
    }

    private function ingestion(
        RecordingWebResearchProvider $provider,
        DataUnitRepositoryInterface $dataUnits,
        InMemoryWorkFolderLinkRepository $links,
        ?CreditReservationService $reservations = null,
        bool $chargeForDataUnits = false,
    ): WebIngestionService {
        $urlGuard = new WebResearchUrlGuard();
        if ($reservations === null) {
            $creditBilling = $this->createMock(BillingService::class);
            $creditBilling->method('isBillable')->willReturn(false);
            $reservations = $this->reservationService($creditBilling);
        }
        $billing = new WebIngestionBillingService(
            $provider,
            new CostCalculator(
                $this->createMock(ModelRegistry::class),
                ['web_research' => $chargeForDataUnits ? 1 : 0],
            ),
            $reservations,
            chargeForDataUnits: $chargeForDataUnits,
        );
        $operations = new WebIngestionOperationService(
            $reservations,
        );
        $sources = new WebIngestionSourceService($dataUnits, $links);
        $pages = new WebIngestionPageService(
            $urlGuard,
            $sources,
            new WebIngestionEmbeddingService(
                $this->createMock(AiServiceFactoryInterface::class),
                new WebIngestionEmbeddingResultService(
                    $this->createMock(VectorStoreInterface::class),
                ),
                $billing,
                $operations,
            ),
        );
        $scrapes = new WebIngestionScrapeService(
            $provider,
            $urlGuard,
            $billing,
            $operations,
        );
        $imports = new WebIngestionImportService(
            $scrapes,
            $pages,
            $sources,
        );

        return new WebIngestionService(
            new WebIngestionPreviewService(
                $provider,
                $urlGuard,
                new WebIngestionPreviewReservationService(
                    $billing,
                    $operations,
                ),
            ),
            $imports,
            new WebIngestionCrawlService(
                $provider,
                $billing,
                new WebIngestionCrawlLaunchService(
                    $provider,
                    $billing,
                    $operations,
                    new WebIngestionCrawlRequestService(
                        $provider,
                        $urlGuard,
                        $billing,
                        $operations,
                    ),
                ),
                new WebIngestionSyncLeaseService(),
                $imports,
            ),
            $scrapes,
        );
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
        $entityManager = $this->createMock(
            EntityManagerInterface::class,
        );
        $entityManager->method('getConnection')->willReturn($connection);

        return new CreditReservationService($entityManager, $billing);
    }
}

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses
final class SingleWebMonitorRepository implements WebMonitorRepositoryInterface
{
    public function __construct(
        private WebMonitorEntity $monitor,
    ) {
    }

    public function add(WebMonitorEntity $monitor): static
    {
        return $this;
    }

    public function remove(WebMonitorEntity $monitor): static
    {
        return $this;
    }

    public function ofId(Id $id): WebMonitorEntity
    {
        return $this->monitor;
    }

    public function dueActive(int $limit = 20): Iterator
    {
        yield $this->monitor;
    }

    public function filterByFolder(WorkFolderEntity $folder): static
    {
        return $this;
    }

    public function getIterator(): Iterator
    {
        yield $this->monitor;
    }

    public function slice(int $start, int $size = 20): static
    {
        return $this;
    }

    public function count(): int
    {
        return 1;
    }

    public function flush(): void
    {
    }

    public function setMaxResults(MaxResults $maxResults): static
    {
        return $this;
    }
}

final class WebMonitorCronDataUnitRepository implements DataUnitRepositoryInterface
{
    /** @var array<string,AbstractDataUnitEntity> */
    private array $units = [];

    public function add(AbstractDataUnitEntity $unit): static
    {
        $this->units[$this->key($unit->getId())] = $unit;

        return $this;
    }

    public function remove(AbstractDataUnitEntity $unit): static
    {
        unset($this->units[$this->key($unit->getId())]);

        return $this;
    }

    public function isInUse(Id|AbstractDataUnitEntity $unit): bool
    {
        return false;
    }

    public function ofId(Id $id): AbstractDataUnitEntity
    {
        $key = $this->key($id);
        if (!isset($this->units[$key])) {
            throw new DataUnitNotFoundException($id);
        }

        return $this->units[$key];
    }

    public function filterByUser(Id|UserEntity $user): static
    {
        return $this;
    }
    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static
    {
        return $this;
    }
    public function filterById(Id|array $ids): static
    {
        return $this;
    }
    public function excludeOwnedBy(Id|UserEntity $user): static
    {
        return $this;
    }
    public function filterByAccessScope(Scope $scope, null|Id|UserEntity $user = null, null|Id|WorkspaceEntity $workspace = null): static
    {
        return $this;
    }
    public function filterByType(Type $type): static
    {
        return $this;
    }
    public function search(string $terms): static
    {
        return $this;
    }
    public function sort(SortDirection $dir, ?SortParameter $param = null): static
    {
        return $this;
    }
    public function startingAfter(AbstractDataUnitEntity $cursor): Iterator
    {
        return new ArrayIterator([]);
    }
    public function endingBefore(AbstractDataUnitEntity $cursor): Iterator
    {
        return new ArrayIterator([]);
    }
    public function getIterator(): Iterator
    {
        return new ArrayIterator(array_values($this->units));
    }
    public function slice(int $start, int $size = 20): static
    {
        return $this;
    }
    public function count(): int
    {
        return count($this->units);
    }
    public function flush(): void
    {
    }
    public function setMaxResults(MaxResults $maxResults): static
    {
        return $this;
    }

    private function key(Id $id): string
    {
        return (string) $id->getValue();
    }
}
