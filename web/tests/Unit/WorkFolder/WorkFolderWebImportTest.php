<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use Ai\Application\Services\WebIngestionBillingService;
use Ai\Application\Services\WebIngestionCrawlAdmissionService;
use Ai\Application\Services\WebIngestionCrawlLaunchService;
use Ai\Application\Services\WebIngestionCrawlRequestService;
use Ai\Application\Services\WebIngestionCrawlService;
use Ai\Application\Services\WebIngestionEmbeddingService;
use Ai\Application\Services\WebIngestionEmbeddingResultService;
use Ai\Application\Services\WebIngestionImportService;
use Ai\Application\Services\WebIngestionOperationService;
use Ai\Application\Services\WebIngestionPageService;
use Ai\Application\Services\WebIngestionPreviewService;
use Ai\Application\Services\WebIngestionPreviewReservationService;
use Ai\Application\Services\WebIngestionProviderCallClaimedException;
use Ai\Application\Services\WebIngestionScrapeService;
use Ai\Application\Services\WebIngestionService;
use Ai\Application\Services\WebIngestionSourceService;
use Ai\Application\Services\WebIngestionSyncLeaseService;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Embedding\EmbeddingResponse;
use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Embedding;
use Ai\Domain\ValueObjects\EmbeddingMap;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use ArrayIterator;
use Billing\Domain\Services\BillingService;
use Billing\Domain\Services\CreditReservationService;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Dataset\Domain\ValueObjects\Scope;
use Dataset\Domain\ValueObjects\SortParameter;
use Dataset\Domain\ValueObjects\Type;
use Dataset\Domain\ValueObjects\Url;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Iterator;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Infrastructure\Services\ModelRegistry;
use Shared\Domain\ValueObjects\SortDirection;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryWorkFolderLinkRepository;
use Tests\Unit\Ai\RecordingWebResearchProvider;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Billing\Domain\ValueObjects\CreditCount;

require_once dirname(__DIR__) . '/Ai/RecordingWebResearchProvider.php';

final class WorkFolderWebImportTest extends TestCase
{
    public function testPreviewMapsWebsiteUrlsWithControlledOptions(): void
    {
        $provider = new RecordingWebResearchProvider(
            mapResponse: new WebResearchResponse([
                'success' => true,
                'links' => [
                    ['url' => 'https://example.com/a', 'title' => 'A'],
                    'https://example.com/b',
                ],
                'creditsUsed' => 1,
            ], creditsUsed: 1)
        );

        $service = $this->service($provider);

        $preview = $service->preview('https://example.com', [
            'search' => 'blog',
            'limit' => 50,
            'sitemap' => true,
            'include_subdomains' => true,
            'ignore_query_parameters' => true,
        ]);

        self::assertSame('https://example.com', $provider->lastMapPayload['url']);
        self::assertSame('blog', $provider->lastMapPayload['search']);
        self::assertTrue($provider->lastMapPayload['sitemap']);
        self::assertTrue($provider->lastMapPayload['includeSubdomains']);
        self::assertTrue($provider->lastMapPayload['ignoreQueryParameters']);
        self::assertSame('https://example.com/a', $preview['links'][0]['url']);
        self::assertSame('https://example.com/b', $preview['links'][1]['url']);
    }

    public function testNonChargedPreviewUsesDurableLedgerOnRetry(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(100));
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Research',
            $user,
        );
        $provider = new RecordingWebResearchProvider(
            mapResponse: new WebResearchResponse(
                ['success' => true, 'links' => []],
                creditsUsed: 4,
            ),
        );
        $service = $this->service(
            $provider,
            reservations: $this->defaultReservationService(),
            chargeForDataUnits: false,
        );
        $options = ['idempotency_key' => 'byok-preview-retry'];

        $first = $service->preview(
            'https://example.com',
            $options,
            $folder,
        );
        $second = $service->preview(
            'https://example.com',
            $options,
            $folder,
        );

        self::assertCount(1, $provider->mapPayloads);
        self::assertSame(0.0, (float) $first['credits_charged']);
        self::assertSame($first, $second);
        self::assertSame(
            100.0,
            (float) $workspace->getCreditCount()->value,
        );
    }

    public function testNonChargedScrapeRetryUsesDurableLedger(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(100));
        $provider = new RecordingWebResearchProvider(
            scrapeResponse: new WebResearchResponse(
                [
                    'success' => true,
                    'data' => ['markdown' => 'Durable content'],
                ],
                creditsUsed: 4,
            ),
        );
        $service = $this->service(
            $provider,
            reservations: $this->defaultReservationService(),
            chargeForDataUnits: false,
        );
        $metadata = ['idempotency_key' => 'byok-scrape-retry'];

        $first = $service->scrapePage(
            $workspace,
            'https://example.com/page',
            $metadata,
        );
        $second = $service->scrapePage(
            $workspace,
            'https://example.com/page',
            $metadata,
        );

        self::assertCount(1, $provider->scrapePayloads);
        self::assertSame(
            $first->response->payload,
            $second->response->payload,
        );
        self::assertSame(
            100.0,
            (float) $workspace->getCreditCount()->value,
        );
        $service->completeScrape($second, $workspace);
    }

    public function testMissingProviderBoundIsAllowedOnlyWhenNotCharged(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(100));
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Research',
            $user,
        );
        $nonChargedProvider = new RecordingWebResearchProvider(
            maximumCredits: ['map' => 0],
        );
        $nonCharged = $this->service(
            $nonChargedProvider,
            reservations: $this->defaultReservationService(),
            chargeForDataUnits: false,
        );

        $nonCharged->preview(
            'https://example.com',
            ['idempotency_key' => 'unbounded-byok'],
            $folder,
        );
        self::assertCount(1, $nonChargedProvider->mapPayloads);

        $chargedProvider = new RecordingWebResearchProvider(
            maximumCredits: ['map' => 0],
        );
        $charged = $this->service($chargedProvider);
        try {
            $charged->preview(
                'https://example.com',
                ['idempotency_key' => 'unbounded-billable'],
                $folder,
            );
            self::fail('A billable provider bound is mandatory.');
        } catch (WebResearchRequestException) {
        }
        self::assertCount(0, $chargedProvider->mapPayloads);
    }

    public function testImportsSelectedUrlAsFolderSourceAndDeduplicates(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Research', $user);
        $provider = new RecordingWebResearchProvider(
            scrapeResponse: new WebResearchResponse([
                'success' => true,
                'data' => [
                    'metadata' => ['title' => 'Imported page'],
                    'summary' => '',
                ],
                'creditsUsed' => 2,
            ], creditsUsed: 2)
        );
        $links = new InMemoryWorkFolderLinkRepository();

        $dataUnits = new InMemoryWebImportDataUnitRepository();

        $service = $this->service($provider, $dataUnits, $links);
        $results = $service->importUrls($folder, $user, ['https://example.com/page']);

        self::assertSame('created', $results[0]['status']);
        self::assertSame('Imported page', $results[0]['title']);
        self::assertSame(1, $dataUnits->count());
        self::assertSame(2, $dataUnits->flushes);
        self::assertSame(1, $links->count());

        $link = iterator_to_array($links->getIterator(), false)[0];
        self::assertSame(WorkFolderLinkType::SOURCE, $link->getType());
        self::assertSame('https://example.com/page', $link->getMetadata()['source_url']);

        $duplicate = $service->importUrls($folder, $user, ['https://example.com/page?utm_source=test']);
        self::assertSame('updated', $duplicate[0]['status']);
        self::assertSame(4, $dataUnits->flushes);
        self::assertSame(1, $links->count());
        self::assertCount(2, $provider->scrapePayloads);
    }

    public function testReimportingLinkedUrlRefreshesItsEmbeddingAndMetadata(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Research', $user);
        $provider = new RecordingWebResearchProvider(scrapeResponse: [
            new WebResearchResponse(['success' => true, 'data' => ['markdown' => 'Version one', 'metadata' => ['title' => 'Initial']]]),
            new WebResearchResponse(['success' => true, 'data' => ['markdown' => 'Version two changed', 'metadata' => ['title' => 'Updated']]]),
        ]);
        $links = new InMemoryWorkFolderLinkRepository();
        $dataUnits = new InMemoryWebImportDataUnitRepository();
        $embedding = $this->createMock(EmbeddingServiceInterface::class);
        $embedding->method('generateEmbedding')->willReturn(new EmbeddingResponse(new Embedding(), new CreditCount(0)));
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($embedding);
        $ids = [];
        $store = $this->createMock(VectorStoreInterface::class);
        $store->expects(self::exactly(2))->method('upsert')->willReturnCallback(static function (Id $id) use (&$ids): void {
            $ids[] = (string) $id;
        });
        $service = $this->service($provider, $dataUnits, $links, $factory, $store);

        $created = $service->importUrls($folder, $user, ['https://example.com/page']);
        $updated = $service->importUrls($folder, $user, ['https://example.com/page?tracking=1']);

        self::assertSame('created', $created[0]['status']);
        self::assertSame('updated', $updated[0]['status']);
        self::assertSame($ids[0], $ids[1]);
        self::assertSame('Updated', iterator_to_array($links->getIterator(), false)[0]->getTitle());
        self::assertSame(hash('sha256', 'Version two changed'), iterator_to_array($links->getIterator(), false)[0]->getMetadata()['content_hash']);
        self::assertSame(1, $dataUnits->count());
    }

    public function testAnImportIsBoundedSoTheRequestCannotDieHalfway(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Research', $user);
        $provider = new RecordingWebResearchProvider(
            scrapeResponse: new WebResearchResponse([
                'success' => true,
                'data' => ['metadata' => ['title' => 'Page'], 'summary' => ''],
            ])
        );
        $links = new InMemoryWorkFolderLinkRepository();
        $dataUnits = new InMemoryWebImportDataUnitRepository();
        $service = $this->service($provider, $dataUnits, $links);

        $urls = [];
        for ($i = 0; $i < 40; ++$i) {
            $urls[] = sprintf('https://example.com/page-%d', $i);
        }
        $results = $service->importUrls($folder, $user, $urls);

        // Pages are read one at a time with a 30 s provider timeout each, on a
        // server capped at 120 s. Reading 40 in one request is how the caller
        // ended up with sources created, credits spent, and only a 500 to show
        // for it.
        self::assertCount(25, $provider->scrapePayloads);

        $imported = array_filter($results, static fn(array $r): bool => $r['status'] === 'created');
        $skipped = array_filter($results, static fn(array $r): bool => $r['status'] === 'skipped');
        self::assertCount(25, $imported);
        // The remainder is reported, not silently dropped, so the caller can
        // offer to resume.
        self::assertCount(15, $skipped);
        self::assertSame('https://example.com/page-25', array_values($skipped)[0]['url']);
    }

    public function testAWorkspaceWithoutCreditsCannotSpendTheOperatorsProviderBudget(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(0));
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Research', $user);
        $provider = new RecordingWebResearchProvider(
            scrapeResponse: new WebResearchResponse(['success' => true, 'data' => []])
        );
        $service = $this->service(
            $provider,
            calc: new CostCalculator(
                $this->createMock(ModelRegistry::class),
                ['web_research' => 1],
            ),
        );

        $results = $service->importUrls(
            $folder,
            $user,
            ['https://example.com/page']
        );

        // A bulk request is resumable: insufficient credit stops before the
        // provider call and marks the remaining items instead of turning the
        // whole HTTP request into an opaque error.
        self::assertCount(0, $provider->scrapePayloads);
        self::assertSame('skipped', $results[0]['status']);
        self::assertSame('insufficient_credits', $results[0]['error_code']);
    }

    public function testProviderFailurePayloadNeverExposesInternalMessage(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Research',
            $user,
        );
        $provider = new RecordingWebResearchProvider(
            scrapeResponse: [
                new WebResearchRequestException(
                    'secret upstream diagnostic',
                ),
            ],
        );

        $result = $this->service($provider)->importUrls(
            $folder,
            $user,
            ['https://example.com/page'],
        )[0];

        self::assertSame('provider_error', $result['error_code']);
        self::assertSame(
            'The Web provider request failed.',
            $result['error'],
        );
        self::assertStringNotContainsString(
            'secret',
            $result['error'],
        );
        self::assertMatchesRegularExpression(
            '/^[a-f0-9]{64}$/',
            $result['correlation_id'],
        );
    }

    public function testTheSameUrlTwiceInOneRunIsImportedOnce(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Research', $user);
        $provider = new RecordingWebResearchProvider(
            scrapeResponse: new WebResearchResponse([
                'success' => true,
                'data' => ['metadata' => ['title' => 'Page'], 'summary' => ''],
            ])
        );
        $links = new InMemoryWorkFolderLinkRepository();
        $dataUnits = new InMemoryWebImportDataUnitRepository();
        $service = $this->service($provider, $dataUnits, $links);

        // The folder's links are loaded once per import for speed; a page
        // created mid-run has to join that table or it is imported twice.
        $results = $service->importUrls($folder, $user, [
            'https://example.com/page',
            'https://example.com/page/',
        ]);

        self::assertSame('created', $results[0]['status']);
        self::assertSame('updated', $results[1]['status']);
        self::assertSame(1, $dataUnits->count());
        self::assertSame(1, $links->count());
    }

    public function testSeveralFiltersAreCombinedIntoOneDeduplicatedList(): void
    {
        // The provider's search takes one query at a time, so the field's own
        // promise — "blog, tarifs, docs" — needs one lookup per term, merged.
        $provider = new RecordingWebResearchProvider(mapResponse: [
            new WebResearchResponse(['success' => true, 'links' => [
                ['url' => 'https://example.com/blog/un'],
                ['url' => 'https://example.com/commun'],
            ]], creditsUsed: 1),
            new WebResearchResponse(['success' => true, 'links' => [
                ['url' => 'https://example.com/tarifs'],
                ['url' => 'https://example.com/commun'],
            ]], creditsUsed: 1),
        ]);

        $result = $this->service($provider)->preview('https://example.com', [
            'search' => 'blog, tarifs',
            'limit' => 50,
        ]);

        self::assertCount(2, $provider->mapPayloads);
        self::assertSame('blog', $provider->mapPayloads[0]['search']);
        self::assertSame('tarifs', $provider->mapPayloads[1]['search']);
        self::assertSame(['blog', 'tarifs'], $result['filters']);

        // A page matching both filters is listed once, and the cost of every
        // lookup is reported rather than only the last one's.
        self::assertSame([
            'https://example.com/blog/un',
            'https://example.com/commun',
            'https://example.com/tarifs',
        ], array_column($result['links'], 'url'));
        self::assertSame(2, $result['credits_used']);
    }

    public function testAnEmptyFilterStillAsksTheProviderOnce(): void
    {
        $provider = new RecordingWebResearchProvider(
            mapResponse: new WebResearchResponse(['success' => true, 'links' => [
                ['url' => 'https://example.com/'],
            ]])
        );

        $this->service($provider)->preview('https://example.com', ['search' => '  ', 'limit' => 10]);

        self::assertCount(1, $provider->mapPayloads);
        self::assertArrayNotHasKey('search', $provider->mapPayloads[0]);
    }

    public function testMappingASiteIsBilledOnceForAllItsFilters(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(100));
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Research', $user);
        $provider = new RecordingWebResearchProvider(mapResponse: [
            new WebResearchResponse(['success' => true, 'links' => []], creditsUsed: 2),
            new WebResearchResponse(['success' => true, 'links' => []], creditsUsed: 3),
        ]);

        $result = $this->service(
            $provider,
            calc: new CostCalculator($this->createMock(ModelRegistry::class), ['web_research' => 2]),
        )->preview('https://example.com', ['search' => 'blog, tarifs'], $folder);

        // Mapping was free to the customer and paid by the operator; combining
        // filters would have multiplied that silently.
        self::assertSame(5, $result['credits_used']);
        self::assertSame(10.0, (float) $result['credits_charged']);
        self::assertSame(90.0, (float) $workspace->getCreditCount()->value);
    }

    public function testSettledPreviewReplayNeverCallsProviderAgain(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Research',
            $user,
        );
        $provider = new RecordingWebResearchProvider(
            mapResponse: new WebResearchResponse([
                'success' => true,
                'links' => [],
            ], creditsUsed: 1),
        );
        $service = $this->service(
            $provider,
            calc: new CostCalculator(
                $this->createMock(ModelRegistry::class),
                ['web_research' => 1],
            ),
        );
        $options = ['idempotency_key' => 'stable-preview-key'];

        $service->preview('https://example.com', $options, $folder);

        $replay = $service->preview(
            'https://example.com',
            $options,
            $folder,
        );

        self::assertCount(1, $provider->mapPayloads);
        self::assertSame(1, $replay['credits_used']);
    }

    public function testEachFilterCostsItsOwnLookupEvenWhenTheProviderReportsNothing(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(100));
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Research', $user);
        // Mapping really does report zero credits against the live provider.
        $provider = new RecordingWebResearchProvider(mapResponse: [
            new WebResearchResponse(['success' => true, 'links' => []], creditsUsed: 0),
            new WebResearchResponse(['success' => true, 'links' => []], creditsUsed: 0),
            new WebResearchResponse(['success' => true, 'links' => []], creditsUsed: 0),
        ]);

        $result = $this->service(
            $provider,
            calc: new CostCalculator($this->createMock(ModelRegistry::class), ['web_research' => 2]),
        )->preview('https://example.com', ['search' => 'blog, tarifs, docs'], $folder);

        // Reservation uses a finite conservative bound, while settlement must
        // preserve the provider's legitimate zero actual usage.
        self::assertCount(3, $provider->mapPayloads);
        self::assertSame(0, $result['credits_used']);
        self::assertSame(0.0, (float) $result['credits_charged']);
    }

    public function testAPreviewWithoutAFolderChargesNobody(): void
    {
        $provider = new RecordingWebResearchProvider(
            mapResponse: new WebResearchResponse(['success' => true, 'links' => []], creditsUsed: 4)
        );

        // Callers with no folder in hand keep the previous behaviour instead of
        // guessing which workspace should pay.
        $result = $this->service($provider)->preview('https://example.com', []);

        self::assertSame(0.0, (float) $result['credits_charged']);
    }

    public function testReadingAPageIsBilledToTheWorkspaceAtTheWebResearchRate(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(100));
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Research', $user);
        $provider = new RecordingWebResearchProvider(
            scrapeResponse: new WebResearchResponse([
                'success' => true,
                'data' => ['metadata' => ['title' => 'Page'], 'summary' => ''],
            ], creditsUsed: 4)
        );

        // 2 credits per provider unit, the same rate the chat's web tools use.
        $service = $this->service(
            $provider,
            new InMemoryWebImportDataUnitRepository(),
            new InMemoryWorkFolderLinkRepository(),
            calc: new CostCalculator($this->createMock(ModelRegistry::class), ['web_research' => 2]),
        );

        $results = $service->importUrls($folder, $user, ['https://example.com/page']);

        // The page read used to be fetched from the provider, reported, and
        // never charged: the operator paid Firecrawl for every customer.
        self::assertSame(8.0, (float) $results[0]['read_credits_charged']);
        self::assertSame(92.0, (float) $workspace->getCreditCount()->value);
    }

    public function testAChargedBatchStopsBeforeTheNextProviderCallWhenReservationFails(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Research',
            $user,
        );
        $provider = new RecordingWebResearchProvider(
            scrapeResponse: new WebResearchResponse([
                'success' => true,
                'data' => ['metadata' => ['title' => 'Page'], 'summary' => ''],
            ], creditsUsed: 1)
        );
        $attempt = 0;
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->method('reserve')->willReturnCallback(
            static function () use (&$attempt): void {
                $attempt++;
                if ($attempt > 1) {
                    throw new InsufficientCreditsException();
                }
            }
        );
        $reservations = $this->reservationService($billing);

        $service = $this->service(
            $provider,
            new InMemoryWebImportDataUnitRepository(),
            new InMemoryWorkFolderLinkRepository(),
            reservations: $reservations,
            calc: new CostCalculator(
                $this->createMock(ModelRegistry::class),
                ['web_research' => 1],
            ),
        );
        $urls = [];
        for ($index = 0; $index < 25; ++$index) {
            $urls[] = 'https://example.com/page-' . $index;
        }
        $results = $service->importUrls($folder, $user, $urls);

        self::assertCount(1, $provider->scrapePayloads);
        self::assertSame('created', $results[0]['status']);
        self::assertSame('skipped', $results[1]['status']);
        self::assertSame('insufficient_credits', $results[1]['error_code']);
        self::assertCount(24, array_filter(
            $results,
            static fn(array $result): bool =>
                ($result['status'] ?? null) === 'skipped',
        ));
    }

    public function testCrawlBlocksWithoutEmbeddingWhenItsPageReservationFails(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Research',
            $user,
        );
        $provider = new RecordingWebResearchProvider(
            crawlResponse: new WebResearchResponse([
                'success' => true,
                'id' => 'crawl-reserved',
                'status' => 'completed',
                'data' => [[
                    'url' => 'https://example.com/page',
                    'markdown' => 'Paid content which requires an embedding.',
                ]],
            ], creditsUsed: 1, id: 'crawl-reserved')
        );
        $attempt = 0;
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->method('reserve')->willReturnCallback(
            static function () use (&$attempt): void {
                $attempt++;
                if ($attempt >= 1) {
                    throw new InsufficientCreditsException();
                }
            }
        );
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');
        $store = $this->createMock(VectorStoreInterface::class);
        $store->expects(self::never())->method('upsert');
        $service = $this->service(
            $provider,
            new InMemoryWebImportDataUnitRepository(),
            new InMemoryWorkFolderLinkRepository(),
            $factory,
            $store,
            new CostCalculator(
                $this->createMock(ModelRegistry::class),
                [
                    'web_research' => 1,
                    'text-embedding-3-small' => 1,
                ],
            ),
            $this->reservationService($billing),
        );

        $job = new \Ai\Domain\Entities\WebIngestionJobEntity(
            $workspace,
            $user,
            $folder,
            'https://example.com',
            1,
        );
        $job->markRunning('crawl-reserved');
        $service->syncCrawlJob($job);

        self::assertSame('blocked_credits', $job->getStatus());
        self::assertSame(
            'insufficient_credits',
            $job->getMetadata()['error_code']
        );
        self::assertSame(1, $provider->crawlStatusCalls);
    }

    public function testSettledEmbeddingReplaySkipsProviderBeforeLinkPersist(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $provider = new RecordingWebResearchProvider();
        $reservations = $this->defaultReservationService();
        $calculator = new CostCalculator(
            $this->createMock(ModelRegistry::class),
            ['text-embedding-3-small' => 1],
        );
        $billing = new WebIngestionBillingService(
            $provider,
            $calculator,
            $reservations,
        );
        $operations = new WebIngestionOperationService($reservations);
        $content = 'Content embedded before the process crashed.';
        $canonicalUrl = 'example.com/page';
        $model = new Model('text-embedding-3-small');
        $handle = $billing->reserve(
            $workspace,
            $billing->estimateEmbeddingCost($content, $model),
            $model,
            'web_import_embedding',
            $operations->operationCorrelation(
                'provider-job',
                $canonicalUrl . ':' . hash('sha256', $content),
            ),
            requestFingerprint: $operations->fingerprint([
                'operation' => 'embedding',
                'model' => $model->value,
                'content_hash' => hash('sha256', $content),
            ]),
        );
        self::assertNotNull($handle);
        $billing->settle(
            $handle,
            $workspace,
            new CreditCount(1),
            $model,
        );

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');
        $store = $this->createMock(VectorStoreInterface::class);
        $store->expects(self::never())->method('upsert');
        $source = new LinkUnitEntity(new Url('https://example.com/page'));
        $source->setOwner($workspace, $user);
        $embeddings = new WebIngestionEmbeddingService(
            $factory,
            new WebIngestionEmbeddingResultService($store),
            $billing,
            $operations,
        );

        $cost = $embeddings->embed(
            $workspace,
            $source,
            $content,
            'provider-job',
            $canonicalUrl,
        );

        self::assertSame(0.0, (float) $cost->value);
    }

    public function testPartialPreviewSettlesCompletedMapsAndReplaysWithoutEgress(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(100));
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Research',
            $user,
        );
        $provider = new RecordingWebResearchProvider(mapResponse: [
            new WebResearchResponse(
                ['success' => true, 'links' => []],
                creditsUsed: 2,
            ),
            new WebResearchRequestException('provider failed'),
            new WebResearchResponse(
                ['success' => true, 'links' => []],
                creditsUsed: 9,
            ),
        ]);
        $service = $this->service(
            $provider,
            calc: new CostCalculator(
                $this->createMock(ModelRegistry::class),
                ['web_research' => 1],
            ),
        );
        $options = [
            'search' => 'one,two,three',
            'idempotency_key' => 'partial-preview',
        ];

        try {
            $service->preview(
                'https://example.com',
                $options,
                $folder,
            );
            self::fail('The second provider failure must be visible.');
        } catch (WebResearchRequestException) {
            self::assertCount(2, $provider->mapPayloads);
        }

        $replay = $service->preview(
            'https://example.com',
            $options,
            $folder,
        );

        self::assertCount(2, $provider->mapPayloads);
        self::assertTrue($replay['partial']);
        self::assertSame(2, $replay['credits_used']);
        self::assertSame(
            98.0,
            (float) $workspace->getCreditCount()->value,
        );
    }

    public function testPreviewSettlesActualCostWhenResultStorageFails(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(100));
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Research',
            $user,
        );
        [$reservations, $connection] =
            $this->defaultReservationFixture();
        $this->failProviderResultWrites($connection);
        $provider = new RecordingWebResearchProvider(
            mapResponse: new WebResearchResponse(
                ['success' => true, 'links' => []],
                creditsUsed: 1,
            ),
        );
        $service = $this->service(
            $provider,
            reservations: $reservations,
        );

        try {
            $service->preview(
                'https://example.com',
                ['idempotency_key' => 'preview-store-failure'],
                $folder,
            );
            self::fail('Provider-result storage must fail.');
        } catch (\Throwable) {
        }

        self::assertCount(1, $provider->mapPayloads);
        self::assertSame(
            99.0,
            (float) $workspace->getCreditCount()->value,
        );
    }

    public function testPartialPreviewSettlesActualCostWhenResultStorageFails(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(100));
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Research',
            $user,
        );
        [$reservations, $connection] =
            $this->defaultReservationFixture();
        $this->failProviderResultWrites($connection);
        $provider = new RecordingWebResearchProvider(mapResponse: [
            new WebResearchResponse(
                ['success' => true, 'links' => []],
                creditsUsed: 1,
            ),
            new WebResearchRequestException('provider failed'),
        ]);
        $service = $this->service(
            $provider,
            reservations: $reservations,
        );

        try {
            $service->preview(
                'https://example.com',
                [
                    'search' => 'one,two',
                    'idempotency_key' => 'partial-store-failure',
                ],
                $folder,
            );
            self::fail('Provider-result storage must fail.');
        } catch (\Throwable) {
        }

        self::assertCount(2, $provider->mapPayloads);
        self::assertSame(
            99.0,
            (float) $workspace->getCreditCount()->value,
        );
    }

    public function testPreviewReservesEveryMapBeforeFirstProviderCall(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(2));
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Research',
            $user,
        );
        $provider = new RecordingWebResearchProvider();
        $service = $this->service(
            $provider,
            calc: new CostCalculator(
                $this->createMock(ModelRegistry::class),
                ['web_research' => 1],
            ),
        );

        $this->expectException(InsufficientCreditsException::class);
        try {
            $service->preview(
                'https://example.com',
                ['search' => 'one,two,three'],
                $folder,
            );
        } finally {
            self::assertCount(0, $provider->mapPayloads);
        }
    }

    public function testCompletedCrawlLaunchWithoutProviderIdStaysFailed(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(100));
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Research',
            $user,
        );
        $provider = new RecordingWebResearchProvider(
            crawlResponse: new WebResearchResponse(
                ['success' => true],
                creditsUsed: 2,
            ),
        );
        $service = $this->service($provider);
        $job = new \Ai\Domain\Entities\WebIngestionJobEntity(
            $workspace,
            $user,
            $folder,
            'https://example.com',
            1,
        );
        $job->markLaunching('invalid-provider-response');

        $service->syncCrawlJob($job);

        self::assertSame(
            \Ai\Domain\Entities\WebIngestionJobEntity::STATUS_FAILED,
            $job->getStatus(),
        );
        self::assertSame(
            'provider_invalid_response',
            $job->getMetadata()['last_error'],
        );
        self::assertSame(1, $provider->crawlCalls);
    }

    public function testCrawlAcceptanceStorageFailureNeverRepeatsProviderCall(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(100));
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Research',
            $user,
        );
        [$reservations, $connection] =
            $this->defaultReservationFixture();
        $this->failProviderResultWrites($connection);
        $provider = new RecordingWebResearchProvider(
            crawlResponse: new WebResearchResponse(
                ['success' => true, 'id' => 'accepted-crawl'],
                creditsUsed: 2,
                id: 'accepted-crawl',
            ),
        );
        $billing = new WebIngestionBillingService(
            $provider,
            new CostCalculator(
                $this->createMock(ModelRegistry::class),
                ['web_research' => 1],
            ),
            $reservations,
        );
        $operations = new WebIngestionOperationService($reservations);
        $requests = new WebIngestionCrawlRequestService(
            $provider,
            new WebResearchUrlGuard(),
            $billing,
            $operations,
        );
        $launch = new WebIngestionCrawlLaunchService(
            $provider,
            $billing,
            $operations,
            $requests,
        );
        $job = $requests->prepare(
            $folder,
            $user,
            'https://example.com',
            2,
            ['idempotency_key' => 'crawl-store-failure'],
        );
        $launch->begin($job);
        self::assertTrue($job->isLaunching());
        self::assertSame(0, $provider->crawlCalls);
        self::assertSame(
            'reserved',
            $operations->status(
                $job->getCreditReservationId(),
                $workspace,
            ),
        );

        $storageFailure = null;
        try {
            $launch->complete($job);
        } catch (\Throwable $error) {
            $storageFailure = $error;
        }
        self::assertNotNull($storageFailure);
        self::assertSame(1, $provider->crawlCalls);
        self::assertSame(
            'executing',
            $operations->status(
                $job->getCreditReservationId(),
                $workspace,
            ),
        );
        self::assertNull($operations->result(
            $job->getCreditReservationId(),
            $workspace,
        ));

        $retryFailure = null;
        try {
            $launch->complete($job);
        } catch (\Throwable $error) {
            $retryFailure = $error;
        }

        self::assertInstanceOf(
            WebIngestionProviderCallClaimedException::class,
            $retryFailure,
        );
        self::assertSame(1, $provider->crawlCalls);
        self::assertTrue($job->isLaunching());
        self::assertSame(
            'executing',
            $operations->status(
                $job->getCreditReservationId(),
                $workspace,
            ),
        );
    }

    public function testCrawlReplayReadsDurableResultBeforeExecutingGuard(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(100));
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Research',
            $user,
        );
        $reservations = $this->defaultReservationService();
        $provider = new RecordingWebResearchProvider();
        $billing = new WebIngestionBillingService(
            $provider,
            new CostCalculator(
                $this->createMock(ModelRegistry::class),
                ['web_research' => 1],
            ),
            $reservations,
        );
        $operations = new WebIngestionOperationService($reservations);
        $requests = new WebIngestionCrawlRequestService(
            $provider,
            new WebResearchUrlGuard(),
            $billing,
            $operations,
        );
        $launch = new WebIngestionCrawlLaunchService(
            $provider,
            $billing,
            $operations,
            $requests,
        );
        $job = $requests->prepare(
            $folder,
            $user,
            'https://example.com',
            2,
            ['idempotency_key' => 'durable-crawl-result'],
        );
        $launch->begin($job);
        $billing->claimProviderCall(
            $job->getCreditReservationId(),
            $workspace,
        );
        $operations->store(
            $job->getCreditReservationId(),
            $workspace,
            ['crawl' => [
                'payload' => [
                    'success' => true,
                    'id' => 'durable-crawl',
                ],
                'credits_used' => 2,
                'id' => 'durable-crawl',
                'warning' => null,
            ]],
        );

        $launch->complete($job);

        self::assertSame(0, $provider->crawlCalls);
        self::assertSame('durable-crawl', $job->getProviderJobId());
        self::assertSame(
            \Ai\Domain\Entities\WebIngestionJobEntity::STATUS_RUNNING,
            $job->getStatus(),
        );
    }

    public function testSecondDatabasePollerMakesNoProviderOrEmbeddingCall(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(100));
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Research',
            $user,
        );
        $job = new \Ai\Domain\Entities\WebIngestionJobEntity(
            $workspace,
            $user,
            $folder,
            'https://example.com',
            1,
        );
        $job->markRunning('provider-job');
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $connection->executeStatement(<<<'SQL'
CREATE TABLE web_ingestion_job (
 id BLOB PRIMARY KEY, status VARCHAR(32) NOT NULL,
 provider_job_id VARCHAR(255) NULL,
 credits_used INTEGER NOT NULL DEFAULT 0, metadata TEXT NULL,
 updated_at DATETIME NULL, sync_lease_token VARCHAR(64) NULL,
 sync_lease_expires_at DATETIME NULL
)
SQL);
        $connection->insert('web_ingestion_job', [
            'id' => \Ramsey\Uuid\Uuid::fromString(
                (string) $job->getId(),
            )->getBytes(),
            'status' => $job->getStatus(),
            'provider_job_id' => $job->getProviderJobId(),
            'credits_used' => 0,
            'metadata' => '{}',
        ], ['id' => \Doctrine\DBAL\ParameterType::BINARY]);
        $entityManager = $this->createMock(
            EntityManagerInterface::class,
        );
        $entityManager->method('getConnection')
            ->willReturn($connection);
        $leases = new WebIngestionSyncLeaseService($entityManager);
        self::assertNotNull($leases->acquire($job));
        $factory = $this->createMock(
            AiServiceFactoryInterface::class,
        );
        $factory->expects(self::never())->method('create');
        $provider = new RecordingWebResearchProvider();
        $service = $this->service(
            $provider,
            factory: $factory,
            syncLeases: $leases,
        );

        $service->syncCrawlJob($job);

        self::assertSame(0, $provider->crawlStatusCalls);
        self::assertSame(
            100.0,
            (float) $workspace->getCreditCount()->value,
        );
    }

    public function testNonChargedCrawlAdmissionReusesOneDurableJob(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(100));
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Research',
            $user,
        );
        [$reservations, $connection] =
            $this->defaultReservationFixture();
        $provider = new RecordingWebResearchProvider();
        $billing = new WebIngestionBillingService(
            $provider,
            new CostCalculator(
                $this->createMock(ModelRegistry::class),
                ['web_research' => 1],
            ),
            $reservations,
            chargeForDataUnits: false,
        );
        $operations = new WebIngestionOperationService($reservations);
        $sources = new WebIngestionSourceService(
            $this->createMock(DataUnitRepositoryInterface::class),
            new InMemoryWorkFolderLinkRepository(),
        );
        $pages = new WebIngestionPageService(
            new WebResearchUrlGuard(),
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
            new WebResearchUrlGuard(),
            $billing,
            $operations,
        );
        $imports = new WebIngestionImportService(
            $scrapes,
            $pages,
            $sources,
        );
        $requests = new WebIngestionCrawlRequestService(
            $provider,
            new WebResearchUrlGuard(),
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
        $jobs = new class implements
            \Ai\Domain\Repositories\WebIngestionJobRepositoryInterface
        {
            /** @var array<string,\Ai\Domain\Entities\WebIngestionJobEntity> */
            private array $jobs = [];

            public function add(
                \Ai\Domain\Entities\WebIngestionJobEntity $job,
            ): static {
                $this->jobs[(string) $job->getId()] = $job;
                return $this;
            }

            public function remove(
                \Ai\Domain\Entities\WebIngestionJobEntity $job,
            ): static {
                unset($this->jobs[(string) $job->getId()]);
                return $this;
            }

            public function ofId(
                Id $id,
            ): \Ai\Domain\Entities\WebIngestionJobEntity {
                return $this->jobs[(string) $id];
            }

            public function ofCreditReservationId(
                string $reservationId,
            ): ?\Ai\Domain\Entities\WebIngestionJobEntity {
                foreach ($this->jobs as $job) {
                    if (
                        $job->getCreditReservationId()
                            === $reservationId
                    ) {
                        return $job;
                    }
                }
                return null;
            }

            public function filterByFolder(
                WorkFolderEntity $folder,
            ): static {
                return $this;
            }

            public function getIterator(): Iterator
            {
                return new ArrayIterator(array_values($this->jobs));
            }

            public function slice(int $start, int $size = 20): static
            {
                return $this;
            }

            public function count(): int
            {
                return count($this->jobs);
            }

            public function flush(): void
            {
            }

            public function setMaxResults(
                MaxResults $maxResults,
            ): static {
                return $this;
            }
        };
        $entityManager = $this->createMock(
            EntityManagerInterface::class,
        );
        $entityManager->method('getConnection')
            ->willReturn($connection);
        $entityManager->method('refresh')
            ->willReturnCallback(
                static function (
                    \Ai\Domain\Entities\WebIngestionJobEntity $job,
                ): void {
                    $job->markLaunching('winning-request');
                },
            );
        $admission = new WebIngestionCrawlAdmissionService(
            $entityManager,
            $jobs,
            $requests,
            $launch,
        );
        $options = ['idempotency_key' => 'same-byok-crawl'];

        $first = $admission->admit(
            $folder,
            $user,
            'https://example.com',
            10,
            $options,
        );
        $second = $admission->admit(
            $folder,
            $user,
            'https://example.com',
            10,
            $options,
        );

        self::assertSame($first, $second);
        self::assertSame(1, $jobs->count());
        self::assertSame(0, $provider->crawlCalls);
        $billing->claimProviderCall(
            (string) $first->getCreditReservationId(),
            $workspace,
        );
        $racingRetry = $admission->admitAndLaunch(
            $folder,
            $user,
            'https://example.com',
            10,
            $options,
        );
        self::assertSame($first, $racingRetry);
        self::assertTrue($racingRetry->isLaunching());
        self::assertSame(0, $provider->crawlCalls);
        self::assertSame(
            100.0,
            (float) $workspace->getCreditCount()->value,
        );
    }

    public function testEmbeddingUpsertFailureReplaysStoredVectorWithoutProvider(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(100));
        $provider = new RecordingWebResearchProvider();
        $reservations = $this->defaultReservationService();
        $billing = new WebIngestionBillingService(
            $provider,
            new CostCalculator(
                $this->createMock(ModelRegistry::class),
                ['text-embedding-3-small' => 1],
            ),
            $reservations,
        );
        $embedding = $this->createMock(
            EmbeddingServiceInterface::class,
        );
        $embedding->expects(self::once())
            ->method('generateEmbedding')
            ->willReturn(new EmbeddingResponse(
                new Embedding(new EmbeddingMap('content', [0.5])),
                new CreditCount(1),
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
                        throw new \RuntimeException('store unavailable');
                    }
                },
            );
        $service = new WebIngestionEmbeddingService(
            $factory,
            new WebIngestionEmbeddingResultService($store),
            $billing,
            new WebIngestionOperationService($reservations),
        );
        $source = new LinkUnitEntity(
            new Url('https://example.com/page'),
        );

        try {
            $service->embed(
                $workspace,
                $source,
                'durable content',
                'scrape-id',
                'example.com/page',
            );
            self::fail('The first vector upsert must fail.');
        } catch (\RuntimeException) {
        }

        $replayCost = $service->embed(
            $workspace,
            $source,
            'durable content',
            'scrape-id',
            'example.com/page',
        );

        self::assertSame(0.0, (float) $replayCost->value);
        self::assertSame(
            99.0,
            (float) $workspace->getCreditCount()->value,
        );
    }

    public function testNonChargedEmbeddingRetryUsesDurableLedger(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(100));
        $provider = new RecordingWebResearchProvider();
        $reservations = $this->defaultReservationService();
        $billing = new WebIngestionBillingService(
            $provider,
            new CostCalculator(
                $this->createMock(ModelRegistry::class),
                ['text-embedding-3-small' => 1],
            ),
            $reservations,
            chargeForDataUnits: false,
        );
        $embedding = $this->createMock(
            EmbeddingServiceInterface::class,
        );
        $embedding->expects(self::once())
            ->method('generateEmbedding')
            ->willReturn(new EmbeddingResponse(
                new Embedding(new EmbeddingMap('content', [0.5])),
                new CreditCount(3),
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
                        throw new \RuntimeException('store unavailable');
                    }
                },
            );
        $service = new WebIngestionEmbeddingService(
            $factory,
            new WebIngestionEmbeddingResultService($store),
            $billing,
            new WebIngestionOperationService($reservations),
        );
        $source = new LinkUnitEntity(
            new Url('https://example.com/page'),
        );

        try {
            $service->embed(
                $workspace,
                $source,
                'durable BYOK content',
                'scrape-id',
                'example.com/page',
            );
            self::fail('The first vector upsert must fail.');
        } catch (\RuntimeException) {
        }
        $service->embed(
            $workspace,
            $source,
            'durable BYOK content',
            'scrape-id',
            'example.com/page',
        );

        self::assertSame(
            100.0,
            (float) $workspace->getCreditCount()->value,
        );
    }

    private function service(
        RecordingWebResearchProvider $provider,
        ?DataUnitRepositoryInterface $dataUnits = null,
        ?InMemoryWorkFolderLinkRepository $links = null,
        ?AiServiceFactoryInterface $factory = null,
        ?VectorStoreInterface $store = null,
        ?CostCalculator $calc = null,
        ?CreditReservationService $reservations = null,
        bool $chargeForDataUnits = true,
        ?WebIngestionSyncLeaseService $syncLeases = null,
    ): WebIngestionService {
        $urlGuard = new WebResearchUrlGuard();
        $dataUnits ??= $this->createMock(
            DataUnitRepositoryInterface::class,
        );
        $links ??= new InMemoryWorkFolderLinkRepository();
        $factory ??= $this->createMock(AiServiceFactoryInterface::class);
        $store ??= $this->createMock(VectorStoreInterface::class);
        $reservationService = $reservations
            ?? $this->defaultReservationService();
        $billing = new WebIngestionBillingService(
            $provider,
            // A rate is always configured so the calculator resolves from
            // it and never reaches into the model registry.
            $calc ?? new CostCalculator(
                $this->createMock(ModelRegistry::class),
                [
                    'web_research' => 1,
                    'text-embedding-3-small' => 1,
                ],
            ),
            $reservationService,
            chargeForDataUnits: $chargeForDataUnits,
        );
        $operations = new WebIngestionOperationService(
            $reservationService,
        );
        $sources = new WebIngestionSourceService($dataUnits, $links);
        $embeddings = new WebIngestionEmbeddingService(
            $factory,
            new WebIngestionEmbeddingResultService($store),
            $billing,
            $operations,
        );
        $pages = new WebIngestionPageService(
            $urlGuard,
            $sources,
            $embeddings,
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
            $syncLeases ?? new WebIngestionSyncLeaseService(),
            $imports,
        );

        return new WebIngestionService(
            $preview,
            $imports,
            $crawls,
            $scrapes,
        );
    }

    private function reservationService(
        BillingService $billing,
    ): CreditReservationService {
        return $this->reservationFixture($billing)[0];
    }

    /**
     * @return array{CreditReservationService,\Doctrine\DBAL\Connection}
     */
    private function reservationFixture(
        BillingService $billing,
    ): array {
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

        return [
            new CreditReservationService($em, $billing),
            $connection,
        ];
    }

    private function defaultReservationService(): CreditReservationService
    {
        return $this->defaultReservationFixture()[0];
    }

    /**
     * @return array{CreditReservationService,\Doctrine\DBAL\Connection}
     */
    private function defaultReservationFixture(): array
    {
        $billing = $this->createMock(BillingService::class);
        $billing->method('isBillable')->willReturn(true);
        $billing->method('reserve')->willReturnCallback(
            static function (
                WorkspaceEntity $workspace,
                CreditCount $estimate,
            ): void {
                if (!$workspace->hasSufficientCredit($estimate)) {
                    throw new InsufficientCreditsException();
                }
                $workspace->allocate($estimate);
            }
        );
        $billing->method('release')->willReturnCallback(
            static function (
                WorkspaceEntity $workspace,
                CreditCount $estimate,
            ): void {
                $workspace->unallocate($estimate);
            }
        );
        $billing->method('consume')->willReturnCallback(
            static function (
                WorkspaceEntity $workspace,
                CreditCount $actual,
            ): void {
                $workspace->deductCredit($actual, false);
            }
        );

        return $this->reservationFixture($billing);
    }

    private function failProviderResultWrites(
        \Doctrine\DBAL\Connection $connection,
    ): void {
        $connection->executeStatement(<<<'SQL'
CREATE TRIGGER fail_provider_result_write
BEFORE UPDATE OF provider_result ON credit_reservation
BEGIN
    SELECT RAISE(ABORT, 'provider result storage failed');
END
SQL);
    }
}

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses
final class InMemoryWebImportDataUnitRepository implements DataUnitRepositoryInterface
{
    /** @var array<string,AbstractDataUnitEntity> */
    private array $units = [];

    public int $flushes = 0;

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
        $this->flushes++;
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
