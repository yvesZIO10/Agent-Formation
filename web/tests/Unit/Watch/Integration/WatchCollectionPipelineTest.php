<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Integration;

use Ai\Infrastructure\Services\WebResearch\DnsResolverInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchProviderInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use ArrayIterator;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Tests\Support\AllowAllProviderRateLimiter;
use Tests\Support\Fixtures;
use Watch\Application\Intelligence\WatchAlertPolicy;
use Watch\Application\Intelligence\WatchContentNormalizer;
use Watch\Application\Intelligence\WatchCorroborator;
use Watch\Application\Intelligence\WatchIntelligencePipeline;
use Watch\Application\Intelligence\WatchSemanticChangeDetector;
use Watch\Application\Services\WatchAlertManager;
use Watch\Application\Services\WatchNotificationService;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Entities\WatchSourceEntity;
use Watch\Domain\Intelligence\WatchSignalExtractorInterface;
use Watch\Domain\Notifications\WatchNotificationGatewayInterface;
use Watch\Domain\Repositories\WatchAlertRepositoryInterface;
use Watch\Domain\Repositories\WatchDigestRepositoryInterface;
use Watch\Domain\Repositories\WatchDocumentRepositoryInterface;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;
use Watch\Domain\Repositories\WatchSignalRepositoryInterface;
use Watch\Domain\Repositories\WatchSourceRepositoryInterface;
use Watch\Domain\Services\EvidenceStorageInterface;
use Watch\Domain\ValueObjects\WatchConfiguration;
use Watch\Domain\ValueObjects\WatchMode;
use Watch\Domain\ValueObjects\WatchRunStatus;
use Watch\Domain\ValueObjects\WatchSourceAuthority;
use Watch\Domain\ValueObjects\WatchSourceKind;
use Watch\Domain\ValueObjects\WatchSourceProfile;
use Watch\Infrastructure\Providers\FirecrawlWatchProvider;
use Watch\Infrastructure\Providers\ProviderCircuitBreaker;
use Watch\Infrastructure\Providers\SerperSearchClient;
use Watch\Infrastructure\Providers\SerperWatchDiscoveryProvider;
use Watch\Infrastructure\Providers\WatchProviderRegistry;
use Watch\Infrastructure\Security\WatchFetchPolicy;
use Watch\Infrastructure\Security\WatchUrlGuard;
use Watch\Infrastructure\Temporal\Execute\DefaultWatchStageExecutor;
use Watch\Infrastructure\Temporal\Execute\WatchAnalyzeStage;
use Watch\Infrastructure\Temporal\Execute\WatchCollectStage;
use Watch\Infrastructure\Temporal\Execute\WatchCorroborateStage;
use Watch\Infrastructure\Temporal\Execute\WatchDecideStage;
use Watch\Infrastructure\Temporal\Execute\WatchDeduplicateStage;
use Watch\Infrastructure\Temporal\Execute\WatchDeliverStage;
use Watch\Infrastructure\Temporal\Execute\WatchDeliveryStages;
use Watch\Infrastructure\Temporal\Execute\WatchDiscoverStage;
use Watch\Infrastructure\Temporal\Execute\WatchDiscoveryCollector;
use Watch\Infrastructure\Temporal\Execute\WatchDocumentPersister;
use Watch\Infrastructure\Temporal\Execute\WatchEditorialService;
use Watch\Infrastructure\Temporal\Execute\WatchIntelligenceStages;
use Watch\Infrastructure\Temporal\Execute\WatchNormalizeStage;
use Watch\Infrastructure\Temporal\Execute\WatchPipelineArtifactStore;
use Watch\Infrastructure\Temporal\Execute\WatchPipelineStage;
use Watch\Infrastructure\Temporal\Execute\WatchPersistStage;
use Watch\Infrastructure\Temporal\Execute\WatchPlanningStages;
use Watch\Infrastructure\Temporal\Execute\WatchPlanStage;
use Watch\Infrastructure\Temporal\Execute\WatchSignalHydrator;
use Watch\Infrastructure\Temporal\Execute\WatchSignalPersister;
use Watch\Infrastructure\Temporal\Execute\WatchStageContext;
use Watch\Infrastructure\Temporal\Execute\WatchStageState;
use Watch\Infrastructure\Temporal\Execute\WatchTerminalStage;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class WatchCollectionPipelineTest extends TestCase
{
    public function testQueuedCronCompletesRealPipelineAcrossTenSeparatePasses(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Queued pipeline', $user);
        $watch = new WatchEntity($workspace, $folder, $user, 'Queued pipeline', WatchMode::URL);
        $run = new WatchRunEntity($watch, 'queued-integration');
        $this->reserve($run);
        $sourceRows = [new WatchSourceEntity($watch, WatchSourceKind::URL, 'https://news.example/imposed', new WatchSourceProfile(0.9))];
        $sources = $this->sourceRepository($sourceRows);
        $storage = new PipelineEvidenceStorage();
        [$registry, $searches, $collections] = $this->providers();
        foreach (WatchPipelineStage::ORDER as $stage) {
            $context = null;
            $executor = $this->executor($watch, $run, $sources, $storage, $registry, $context);
            (new \Watch\Infrastructure\Temporal\Execute\QueuedWatchBatchRunner($context, $executor))->advance($run);
            self::assertTrue((new WatchPipelineArtifactStore($storage))->exists((string) $run->getId(), $stage));
        }
        self::assertSame(WatchRunStatus::SUCCEEDED, $run->getStatus());
        self::assertCount(1, $collections);
        self::assertCount(0, $searches);
        self::assertSame(2, $run->getUsage()['provider_credits']);
    }
    /** @return iterable<string,array{WatchMode,int,int,int}> */
    public static function modes(): iterable
    {
        yield 'url' => [WatchMode::URL, 1, 0, 2];
        yield 'topic' => [WatchMode::TOPIC, 2, 1, 5];
        yield 'hybrid deduplicates imposed and discovered URL' => [WatchMode::HYBRID, 2, 1, 5];
    }

    /** @dataProvider modes */
    public function testUrlTopicAndHybridReachCollectionWithRealProviderAdapters(
        WatchMode $mode,
        int $expectedUrls,
        int $expectedDiscoveryRequests,
        int $expectedCredits,
    ): void {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Pipeline', $user);
        $watch = new WatchEntity(
            $workspace,
            $folder,
            $user,
            $mode->value,
            $mode,
            new WatchConfiguration(topic: $mode === WatchMode::URL ? null : 'market change'),
        );
        $run = new WatchRunEntity($watch, 'pipeline-' . $mode->value);
        $this->reserve($run);
        $sources = $mode === WatchMode::TOPIC ? [] : [
            new WatchSourceEntity(
                $watch,
                WatchSourceKind::URL,
                'https://news.example/imposed',
                new WatchSourceProfile(0.9, WatchSourceAuthority::PRIMARY),
            ),
        ];
        $sourceRepository = $this->sourceRepository($sources);
        $storage = new PipelineEvidenceStorage();
        [$registry, $serperRequests, $firecrawlRequests] = $this->providers();
        $executor = $this->executor($watch, $run, $sourceRepository, $storage, $registry);
        $state = new WatchStageState((string) $watch->getId(), (string) $run->getId(), $run->getIdempotencyKey());

        $state = $executor->execute(WatchPipelineStage::PLAN, $state);
        $state = $executor->execute(WatchPipelineStage::DISCOVER, $state);
        $state = $executor->execute(WatchPipelineStage::COLLECT, $state);
        $manifest = (new WatchPipelineArtifactStore($storage))
            ->get((string) $run->getId(), WatchPipelineStage::COLLECT);

        self::assertCount($expectedUrls, $manifest['items']);
        self::assertCount($expectedDiscoveryRequests, $serperRequests);
        self::assertCount($expectedUrls, $firecrawlRequests);
        self::assertSame($expectedUrls + $expectedDiscoveryRequests, $state->usage['provider_requests']);
        self::assertSame($expectedCredits, $state->usage['provider_credits']);
        self::assertSame($expectedUrls, $state->counts['collected']);
        $rawKeys = array_filter($storage->keys(), static fn(string $key): bool => str_ends_with($key, '.raw'));
        self::assertCount($expectedUrls, $rawKeys);
    }

    public function testHybridKeepsImposedSourceWhenSerperFailsAndMarksRunRecoverablePartial(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Pipeline', $user);
        $watch = new WatchEntity(
            $workspace,
            $folder,
            $user,
            'hybrid',
            WatchMode::HYBRID,
            new WatchConfiguration(topic: 'market change'),
        );
        $run = new WatchRunEntity($watch, 'pipeline-hybrid-serper-failure');
        $this->reserve($run);
        $sources = [
            new WatchSourceEntity(
                $watch,
                WatchSourceKind::URL,
                'https://news.example/imposed',
                new WatchSourceProfile(0.9),
            ),
        ];
        $sourceRepository = $this->sourceRepository($sources);
        $storage = new PipelineEvidenceStorage();
        [$registry, , $firecrawlRequests] = $this->providers(true);
        $executor = $this->executor($watch, $run, $sourceRepository, $storage, $registry);
        $state = new WatchStageState((string) $watch->getId(), (string) $run->getId(), $run->getIdempotencyKey());

        $state = $executor->execute(WatchPipelineStage::PLAN, $state);
        $state = $executor->execute(WatchPipelineStage::DISCOVER, $state);
        $state = $executor->execute(WatchPipelineStage::COLLECT, $state);

        self::assertSame('provider_discovery_failed', $state->errors[0]['code']);
        self::assertTrue($state->errors[0]['retryable']);
        self::assertSame(1, $state->counts['collected']);
        self::assertCount(1, $firecrawlRequests);
    }

    public function testPreferredFirecrawlDiscoveryIsUsedByTheRuntimeWithTheAdmittedLimit(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Pipeline', $user);
        $watch = new WatchEntity(
            $workspace,
            $folder,
            $user,
            'topic',
            WatchMode::TOPIC,
            new WatchConfiguration(
                topic: 'market change',
                provider: ['discovery_provider' => 'firecrawl'],
            ),
        );
        $run = new WatchRunEntity($watch, 'pipeline-preferred-firecrawl');
        $this->reserve($run);
        $sources = [];
        $sourceRepository = $this->sourceRepository($sources);
        $storage = new PipelineEvidenceStorage();
        [$registry, $serperRequests, , $firecrawlSearchRequests] = $this->providers();
        $executor = $this->executor($watch, $run, $sourceRepository, $storage, $registry);
        $state = new WatchStageState((string) $watch->getId(), (string) $run->getId(), $run->getIdempotencyKey());

        $state = $executor->execute(WatchPipelineStage::PLAN, $state);
        $executor->execute(WatchPipelineStage::DISCOVER, $state);

        self::assertCount(0, $serperRequests);
        self::assertCount(1, $firecrawlSearchRequests);
        self::assertSame(100, $firecrawlSearchRequests[0]['limit']);
    }

    public function testInactiveSourceIsIgnoredAndUnreservedDomainNeverReachesProvider(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Pipeline', $user);
        $watch = new WatchEntity($workspace, $folder, $user, 'url', WatchMode::URL);
        $run = new WatchRunEntity($watch, 'pipeline-unreserved-domain');
        $run->reserveQuota(
            0,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            new \DateTimeImmutable('2026-08-01T00:00:00Z'),
        );
        $inactive = new WatchSourceEntity(
            $watch,
            WatchSourceKind::URL,
            'https://news.example/inactive',
        );
        $inactive->markError();
        $sources = [
            $inactive,
            new WatchSourceEntity($watch, WatchSourceKind::DOMAIN, 'news.example'),
        ];
        $sourceRepository = $this->sourceRepository($sources);
        $storage = new PipelineEvidenceStorage();
        [$registry, , $firecrawlRequests] = $this->providers();
        $executor = $this->executor($watch, $run, $sourceRepository, $storage, $registry);
        $state = new WatchStageState((string) $watch->getId(), (string) $run->getId(), $run->getIdempotencyKey());

        $state = $executor->execute(WatchPipelineStage::PLAN, $state);
        $plan = (new WatchPipelineArtifactStore($storage))
            ->get((string) $run->getId(), WatchPipelineStage::PLAN);
        self::assertSame(['https://news.example'], array_column($plan['urls'], 'url'));
        $state = $executor->execute(WatchPipelineStage::DISCOVER, $state);

        try {
            $executor->execute(WatchPipelineStage::COLLECT, $state);
            self::fail('An unreserved collection must fail closed.');
        } catch (\RuntimeException $error) {
            self::assertSame('No watch source could be collected.', $error->getMessage());
        }

        self::assertCount(0, $firecrawlRequests);
        self::assertSame(0.0, $run->getProviderCreditsCommitted());
    }

    public function testProviderSuccessBeforeArtifactFailureKeepsAConservativeDebit(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Pipeline', $user);
        $watch = new WatchEntity($workspace, $folder, $user, 'url', WatchMode::URL);
        $run = new WatchRunEntity($watch, 'pipeline-artifact-crash');
        $run->reserveQuota(
            10,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            new \DateTimeImmutable('2026-08-01T00:00:00Z'),
        );
        $sources = [
            new WatchSourceEntity(
                $watch,
                WatchSourceKind::URL,
                'https://news.example/imposed',
                new WatchSourceProfile(0.9),
            ),
        ];
        $sourceRepository = $this->sourceRepository($sources);
        $storage = new PipelineEvidenceStorage();
        [$registry, , $firecrawlRequests] = $this->providers();
        $executor = $this->executor($watch, $run, $sourceRepository, $storage, $registry);
        $state = new WatchStageState((string) $watch->getId(), (string) $run->getId(), $run->getIdempotencyKey());
        $state = $executor->execute(WatchPipelineStage::PLAN, $state);
        $state = $executor->execute(WatchPipelineStage::DISCOVER, $state);
        $storage->failRawWrites = true;

        try {
            $executor->execute(WatchPipelineStage::COLLECT, $state);
            self::fail('The injected artifact failure must abort the collection activity.');
        } catch (\RuntimeException $error) {
            self::assertSame('No watch source could be collected.', $error->getMessage());
        }

        self::assertCount(1, $firecrawlRequests);
        self::assertSame(8.0, $run->getProviderCreditsReserved());
        self::assertSame(2.0, $run->getProviderCreditsCommitted());
        self::assertSame(WatchRunEntity::QUOTA_RESERVED, $run->getQuotaStatus());

        $run->complete(WatchRunStatus::FAILED);
        self::assertSame(0.0, $run->getProviderCreditsReserved());
        self::assertSame(2.0, $run->getProviderCreditsCommitted());
        self::assertSame(WatchRunEntity::QUOTA_SETTLED, $run->getQuotaStatus());
    }

    public function testEmptyFirecrawlAccountStopsTheCollectionAndGivesTheReservationBack(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Pipeline', $user);
        $watch = new WatchEntity($workspace, $folder, $user, 'url', WatchMode::URL);
        $run = new WatchRunEntity($watch, 'pipeline-empty-account');
        $run->reserveQuota(10, new \DateTimeImmutable('2026-07-01T00:00:00Z'), new \DateTimeImmutable('2026-08-01T00:00:00Z'));
        $sources = [new WatchSourceEntity($watch, WatchSourceKind::URL, 'https://news.example/imposed', new WatchSourceProfile(0.9))];
        [$registry] = $this->providers(firecrawlEmpty: true);
        $executor = $this->executor($watch, $run, $this->sourceRepository($sources), new PipelineEvidenceStorage(), $registry);
        $state = new WatchStageState((string) $watch->getId(), (string) $run->getId(), $run->getIdempotencyKey());
        $state = $executor->execute(WatchPipelineStage::DISCOVER, $executor->execute(WatchPipelineStage::PLAN, $state));

        try {
            $executor->execute(WatchPipelineStage::COLLECT, $state);
            self::fail('An empty provider account must stop the collection.');
        } catch (\Watch\Infrastructure\Providers\WatchProviderAccountEmptyException) {
        }

        // The refused page cost nothing: only the cost actually spent is committed.
        self::assertSame(0.0, $run->getProviderCreditsCommitted());
    }

    /** @param list<WatchSourceEntity> $sources */
    private function sourceRepository(array &$sources): WatchSourceRepositoryInterface
    {
        $repository = $this->createMock(WatchSourceRepositoryInterface::class);
        $repository->method('filterByWatch')->willReturn($repository);
        $repository->method('getIterator')->willReturnCallback(
            static fn(): ArrayIterator => new ArrayIterator($sources)
        );
        $repository->method('findByValue')->willReturnCallback(
            static function (WatchEntity $watch, string $value) use (&$sources): ?WatchSourceEntity {
                foreach ($sources as $source) {
                    if ($source->getValue() === $value) {
                        return $source;
                    }
                }
                return null;
            },
        );
        $repository->method('add')->willReturnCallback(
            static function (WatchSourceEntity $source) use (&$sources, $repository): WatchSourceRepositoryInterface {
                $sources[] = $source;
                return $repository;
            },
        );
        return $repository;
    }

    /**
     * @return array{
     *     WatchProviderRegistry,
     *     \ArrayObject<int,array<string,mixed>>,
     *     \ArrayObject<int,array<string,mixed>>,
     *     \ArrayObject<int,array<string,mixed>>,
     * }
     */
    private function providers(bool $serperFails = false, bool $firecrawlEmpty = false): array
    {
        $guard = $this->urlGuard();
        $limiter = new AllowAllProviderRateLimiter();
        $serperRequests = new \ArrayObject();
        $client = $this->createMock(ClientInterface::class);
        $client->method('sendRequest')->willReturnCallback(
            static function ($request) use ($serperRequests, $serperFails): JsonResponse {
                $serperRequests[] = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                if ($serperFails) {
                    throw new \RuntimeException('Injected Serper outage.');
                }
                return new JsonResponse(['organic' => [
                    ['link' => 'https://news.example/imposed', 'title' => 'Imposed', 'position' => 1],
                    ['link' => 'https://news.example/discovered', 'title' => 'Discovered', 'position' => 2],
                ]]);
            },
        );
        $serper = new SerperWatchDiscoveryProvider(
            new SerperSearchClient(
                $client,
                new RequestFactory(),
                new StreamFactory(),
                new WatchFetchPolicy(),
                'test-key',
            ),
            $guard,
            $limiter,
            new ProviderCircuitBreaker(),
        );
        $firecrawlRequests = new \ArrayObject();
        $firecrawlSearchRequests = new \ArrayObject();
        $web = $this->createMock(WebResearchProviderInterface::class);
        $web->method('isConfigured')->willReturn(true);
        $web->method('estimateMaximumCredits')->willReturn(2);
        $web->method('search')->willReturnCallback(
            static function (array $payload) use ($firecrawlSearchRequests): WebResearchResponse {
                $firecrawlSearchRequests[] = $payload;
                return new WebResearchResponse(['data' => ['web' => [
                    ['url' => 'https://news.example/discovered', 'title' => 'Discovered'],
                ]]], 2, 'search-' . count($firecrawlSearchRequests));
            },
        );
        $web->method('scrape')->willReturnCallback(
            static function (array $payload) use ($firecrawlRequests, $firecrawlEmpty): WebResearchResponse {
                $firecrawlRequests[] = $payload;
                if ($firecrawlEmpty) {
                    throw new \Ai\Infrastructure\Services\WebResearch\WebResearchRequestException('Web research provider credits are exhausted.', 402);
                }
                return new WebResearchResponse(['data' => [
                    'markdown' => '# Material update for ' . $payload['url'],
                    'metadata' => ['sourceURL' => $payload['url'], 'title' => 'Material update'],
                ]], 2, 'request-' . count($firecrawlRequests));
            },
        );
        $firecrawl = new FirecrawlWatchProvider(
            $web,
            $guard,
            new WatchFetchPolicy(),
            $limiter,
            new ProviderCircuitBreaker(),
        );
        return [
            new WatchProviderRegistry($serper, $firecrawl),
            $serperRequests,
            $firecrawlRequests,
            $firecrawlSearchRequests,
        ];
    }

    private function reserve(WatchRunEntity $run): void
    {
        $run->reserveQuota(
            100,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            new \DateTimeImmutable('2026-08-01T00:00:00Z'),
        );
    }

    private function executor(
        WatchEntity $watch,
        WatchRunEntity $run,
        WatchSourceRepositoryInterface $sources,
        PipelineEvidenceStorage $storage,
        WatchProviderRegistry $providers,
        ?WatchStageContext &$batchContext = null,
    ): DefaultWatchStageExecutor {
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $watches->method('find')->willReturn($watch);
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $runs->method('find')->willReturn($run);
        $alertRepository = $this->createMock(WatchAlertRepositoryInterface::class);
        $documents = $this->createMock(WatchDocumentRepositoryInterface::class);
        $signals = $this->createMock(WatchSignalRepositoryInterface::class);
        $artifacts = new WatchPipelineArtifactStore($storage);
        $context = new WatchStageContext($watches, $runs, $artifacts);
        $batchContext = $context;
        $quotas = new \Watch\Application\Services\WatchQuotaPolicy(
            $watches,
            new \Tests\Support\ImmediateWatchQuotaTransaction(),
        );
        $intelligence = new WatchIntelligencePipeline(
            new WatchContentNormalizer(),
            new WatchSemanticChangeDetector(),
            $this->createMock(WatchSignalExtractorInterface::class),
            new WatchCorroborator(new WatchAlertPolicy()),
        );

        return new DefaultWatchStageExecutor(
            $context,
            new WatchPlanningStages(
                new WatchPlanStage($context, $sources),
                new WatchDiscoverStage(
                    $context,
                    $quotas,
                    new WatchDiscoveryCollector(
                        $context,
                        $sources,
                        $providers,
                        $quotas,
                    ),
                ),
                new WatchCollectStage(
                    $context,
                    $sources,
                    $providers,
                    $storage,
                ),
            ),
            new WatchIntelligenceStages(
                new WatchNormalizeStage(
                    $context,
                    $storage,
                    new WatchContentNormalizer(),
                ),
                new WatchDeduplicateStage($context, $documents),
                new WatchAnalyzeStage($context, $storage, $intelligence),
                new WatchCorroborateStage($context, $storage),
            ),
            new WatchPersistStage(
                $context,
                new WatchDocumentPersister($documents, $sources),
                new WatchSignalPersister(
                    $signals,
                    new WatchSignalHydrator(),
                ),
                new WatchEditorialService($context, $signals),
            ),
            new WatchDeliveryStages(
                new WatchDecideStage(
                    $context,
                    $signals,
                    new WatchAlertManager($alertRepository),
                ),
                new WatchDeliverStage(
                    $context,
                    new WatchNotificationService(
                        $alertRepository,
                        $this->createMock(
                            WatchDigestRepositoryInterface::class,
                        ),
                        $this->createMock(
                            WatchNotificationGatewayInterface::class,
                        ),
                    ),
                ),
                new WatchTerminalStage($context),
            ),
        );
    }

    private function urlGuard(): WatchUrlGuard
    {
        $resolver = new class implements DnsResolverInterface {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        };
        return new WatchUrlGuard(new WebResearchUrlGuard($resolver));
    }
}

final class PipelineEvidenceStorage implements EvidenceStorageInterface
{
    /** @var array<string,string> */ private array $contents = [];
    public bool $failRawWrites = false;

    public function put(string $key, string $contents, array $metadata = []): void
    {
        if ($this->failRawWrites && str_ends_with($key, '.raw')) {
            throw new \RuntimeException('Injected raw artifact failure.');
        }
        $this->contents[$key] = $contents;
    }
    public function read(string $key): string
    {
        return $this->contents[$key] ?? throw new \RuntimeException('Missing evidence.');
    }
    public function delete(string $key): void
    {
        unset($this->contents[$key]);
    }
    public function deletePrefix(string $prefix): void
    {
        foreach (array_keys($this->contents) as $key) {
            if ($key === $prefix || str_starts_with($key, $prefix . '/')) {
                unset($this->contents[$key]);
            }
        }
    }
    public function exists(string $key): bool
    {
        return isset($this->contents[$key]);
    }
    /** @return list<string> */ public function keys(): array
    {
        return array_keys($this->contents);
    }
}
