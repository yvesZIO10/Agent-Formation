<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Operations;

use ArrayIterator;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\PlanConfig\WatchConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use DateTimeImmutable;
use Easy\Http\Message\StatusCode;
use Option\Domain\Entities\OptionEntity;
use Presentation\Exceptions\HttpException;
use Option\Domain\Repositories\OptionRepositoryInterface;
use Option\Domain\ValueObjects\Key;
use Option\Domain\ValueObjects\Value;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\Fixtures;
use Tests\Support\ImmediateWatchQuotaTransaction;
use Watch\Application\Services\WatchDiagnosticsService;
use Watch\Application\Services\WatchFailedRunService;
use Watch\Application\Services\WatchFeatureGate;
use Watch\Application\Services\WatchQuotaExceededException;
use Watch\Application\Services\WatchQuotaPolicy;
use Watch\Application\Services\WatchRunAdmissionResult;
use Watch\Application\Services\WatchRunAdmissionServiceInterface;
use Watch\Application\Services\WatchRunDispatcher;
use Watch\Application\Services\WatchRunDispatcherInterface;
use Watch\Application\Services\WatchScheduler;
use Watch\Application\Services\WatchSchedulerHealthProbe;
use Watch\Application\Services\WatchWorkflowLauncherInterface;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Entities\WatchWorkerHeartbeatEntity;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;
use Watch\Domain\Repositories\WatchWorkerHeartbeatRepositoryInterface;
use Watch\Domain\ValueObjects\WatchHealth;
use Watch\Domain\ValueObjects\WatchMode;
use Watch\Domain\ValueObjects\WatchRunStatus;
use Watch\Domain\ValueObjects\WatchStatus;
use Watch\Infrastructure\Observability\NullWatchTelemetry;
use Watch\Infrastructure\Observability\OtlpHttpWatchTelemetry;
use Watch\Infrastructure\Temporal\Execute\WatchPipelineStage;
use Watch\Infrastructure\Temporal\Execute\WatchStageState;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class WatchOperationsTest extends TestCase
{
    public function testPlanConfigurationIsBoundedAndSerialized(): void
    {
        $config = new PlanConfig(['watch' => [
            'active_watch_cap' => -2,
            'monthly_provider_credit_cap' => 250,
            'max_sources_per_run' => 5000,
        ]]);

        self::assertSame(0, $config->watch->activeWatchCap);
        self::assertSame(250, $config->watch->monthlyCreditCap);
        self::assertSame(1000, $config->watch->maxSourcesPerRun);
        // A plan that never grants Veille must stay outside the QA canary.
        self::assertFalse($config->watch->isEnabled);
        $serialized = [
            'is_enabled' => false,
            'active_watch_cap' => 0,
            'monthly_provider_credit_cap' => 250,
            'max_sources_per_run' => 1000,
        ];
        self::assertSame($serialized, $config->watch->jsonSerialize());
        self::assertSame(
            $serialized,
            (new WatchConfig($serialized))->jsonSerialize()
        );

        // A configuration created before the entitlement existed stays closed.
        self::assertFalse((new PlanConfig())->watch->isEnabled);
        self::assertFalse(
            (new PlanConfig(['watch' => ['is_enabled' => false]]))
                ->watch
                ->isEnabled
        );
    }

    public function testPlanEntitlementGatesTheModuleOnTopOfThePlatformSwitch(): void
    {
        [, $enabledWorkspace] = $this->subscribedWatch(10, null, 100);
        [, $disabledWorkspace] = $this->subscribedWatch(10, null, 100, false);

        // Platform switch off: nobody gets the module, whatever the plan says.
        self::assertFalse((new WatchFeatureGate(false))->isEnabledFor($enabledWorkspace));

        $gate = new WatchFeatureGate(true);
        self::assertTrue($gate->isEnabledFor($enabledWorkspace));
        self::assertFalse($gate->isEnabledFor($disabledWorkspace));
        // Missing workspace or subscription is never an implicit entitlement.
        self::assertFalse($gate->isEnabledFor(null));
        [, $workspaceWithoutSubscription] = Fixtures::userAndWorkspace();
        self::assertFalse($gate->isEnabledFor($workspaceWithoutSubscription));

        try {
            $gate->assertEnabled($disabledWorkspace);
            self::fail('A plan without Veille must not reach the module.');
        } catch (HttpException $error) {
            self::assertSame(StatusCode::NOT_FOUND, $error->statusCode);
            self::assertSame('watch_feature_disabled', $error->errorCode);
        }
    }

    public function testPlanFormExposesEveryWatchEntitlementToAdministrators(): void
    {
        $root = dirname(__DIR__, 4);
        $template = (string) file_get_contents($root . '/resources/views/templates/admin/plan.twig');
        $script = (string) file_get_contents($root . '/resources/assets/js/admin/plan.js');
        $navigation = (string) file_get_contents($root . '/resources/views/snippets/navigation.twig');

        // The plan entitlement must be reachable from the plan screen and must
        // hide the navigation entry, like Coach and Visual Studio do.
        self::assertStringContainsString('model.config.watch.is_enabled', $template);
        self::assertStringContainsString('watch_plan_enabled', $navigation);
        self::assertStringContainsString("item.url != '/app/routines' or routines_enabled", $navigation);

        // Every plan level Veille limit enforced by WatchQuotaPolicy must be
        // reachable from the existing plan screen, never only from the database.
        foreach (
            [
            'is_enabled',
            'active_watch_cap',
            'monthly_provider_credit_cap',
            'max_sources_per_run',
            ] as $field
        ) {
            self::assertStringContainsString(
                'model.config.watch.' . $field,
                $template,
                $field . ' must be editable in the plan form.',
            );
            self::assertStringContainsString($field, $script);
        }

        self::assertSame(
            ['is_enabled', 'active_watch_cap', 'monthly_provider_credit_cap', 'max_sources_per_run'],
            array_keys((new PlanConfig())->watch->jsonSerialize()),
        );
    }

    public function testQuotaBlocksCreationAtPlanCap(): void
    {
        [, $workspace] = $this->subscribedWatch(1, null, 5);
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $watches->method('countActiveByWorkspace')->with($workspace)->willReturn(1);
        $policy = new WatchQuotaPolicy($watches, new ImmediateWatchQuotaTransaction());

        $this->expectException(WatchQuotaExceededException::class);
        $policy->assertCanCreate($workspace);
    }

    public function testCompetingCreationsRecheckTheCapInsideTheSerializedSlot(): void
    {
        [, $workspace] = $this->subscribedWatch(1, null, 5);
        $active = 0;
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $watches->method('countActiveByWorkspace')->willReturnCallback(
            static function () use (&$active): int {
                return $active;
            },
        );
        $policy = new WatchQuotaPolicy($watches, new ImmediateWatchQuotaTransaction());

        $policy->withinActiveWatchSlot($workspace, static function () use (&$active): void {
            ++$active;
        });

        try {
            $policy->withinActiveWatchSlot($workspace, static function () use (&$active): void {
                ++$active;
            });
            self::fail('The second contender must not create a watch above the locked cap.');
        } catch (WatchQuotaExceededException $error) {
            self::assertSame('active_watch_cap', $error->quotaCode);
        }

        self::assertSame(1, $active);
    }

    public function testSchedulerDefersRunWhenMonthlyProviderQuotaIsReached(): void
    {
        [$watch] = $this->subscribedWatch(10, 20, 5);
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $watches->method('dueActive')->willReturn(new ArrayIterator([$watch]));
        $watches->expects(self::once())->method('flush');
        $admission = $this->createMock(WatchRunAdmissionServiceInterface::class);
        $admission->method('recoverExpiredReservations')->willReturn([]);
        $admission->method('admit')->willReturn(new WatchRunAdmissionResult(
            WatchRunAdmissionResult::QUOTA_BLOCKED,
            null,
            required: 5,
            remaining: 0,
            resetsAt: new DateTimeImmutable('2026-08-01T00:00:00Z'),
        ));
        $dispatcher = $this->createMock(WatchRunDispatcherInterface::class);
        $dispatcher->expects(self::never())->method('launch');

        $result = (new WatchScheduler(
            $watches,
            $admission,
            $dispatcher,
            new WatchFeatureGate(true),
        ))
            ->dispatchDue(now: new DateTimeImmutable('2026-07-22T12:00:00Z'));

        self::assertSame(1, $result->quotaBlocked);
        self::assertSame(0, $result->started);
        self::assertSame('monthly_provider_credit_cap', $result->errors[0]['code']);
    }

    public function testUsageIsAccumulatedAcrossTemporalStages(): void
    {
        $state = new WatchStageState('watch', 'run', 'key');
        $state = $state->complete(
            WatchPipelineStage::DISCOVER,
            usage: ['provider_requests' => 1, 'provider_credits' => 2],
        );
        $state = $state->complete(
            WatchPipelineStage::COLLECT,
            usage: ['provider_requests' => 3, 'provider_credits' => 5],
        );

        self::assertSame(['provider_requests' => 4, 'provider_credits' => 7], $state->usage);
    }

    public function testFailedRunRetryIsIdempotentWithinTheSameMinute(): void
    {
        [$watch] = $this->subscribedWatch(10, null, 5);
        $failed = (new WatchRunEntity($watch, 'failed'))
            ->addError('provider_timeout', 'Provider timeout.', true)
            ->complete(WatchRunStatus::FAILED);
        $retry = null;
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $runs->expects(self::exactly(2))->method('flush');
        $launcher = $this->createMock(WatchWorkflowLauncherInterface::class);
        $launcher->expects(self::once())->method('start')->willReturn('workflow-retry');
        $admission = $this->createMock(WatchRunAdmissionServiceInterface::class);
        $admission->method('admit')->willReturnCallback(
            static function (
                WatchEntity $watch,
                string $key,
                string $trigger,
                string $workflowId,
            ) use (&$retry): WatchRunAdmissionResult {
                if ($retry !== null) {
                    return new WatchRunAdmissionResult(WatchRunAdmissionResult::EXISTING, $retry);
                }
                $retry = new WatchRunEntity($watch, $key, $trigger, $workflowId);
                return new WatchRunAdmissionResult(
                    WatchRunAdmissionResult::CREATED,
                    $retry,
                    WatchRunAdmissionResult::LAUNCH,
                );
            },
        );
        $service = new WatchFailedRunService(
            $admission,
            new WatchRunDispatcher($runs, $launcher),
            new WatchFeatureGate(true),
        );
        $at = new DateTimeImmutable('2026-07-22T12:34:20Z');

        $first = $service->retry($failed, $at);
        $second = $service->retry($failed, $at->modify('+20 seconds'));

        self::assertSame($first, $second);
        self::assertSame('admin_retry', $first->getTrigger());
    }

    public function testDisabledPlanCannotRetryAProviderRun(): void
    {
        [$watch] = $this->subscribedWatch(10, null, 5, false);
        $failed = (new WatchRunEntity($watch, 'disabled-retry'))
            ->addError('provider_timeout', 'Provider timeout.', true)
            ->complete(WatchRunStatus::FAILED);
        $admission = $this->createMock(
            WatchRunAdmissionServiceInterface::class,
        );
        $admission->expects(self::never())->method('admit');
        $dispatcher = $this->createMock(
            WatchRunDispatcherInterface::class,
        );
        $dispatcher->expects(self::never())->method('launch');

        try {
            (new WatchFailedRunService(
                $admission,
                $dispatcher,
                new WatchFeatureGate(true),
            ))->retry($failed);
            self::fail('A disabled plan must not reach Watch admission.');
        } catch (HttpException $error) {
            self::assertSame(StatusCode::NOT_FOUND, $error->statusCode);
            self::assertSame('watch_feature_disabled', $error->errorCode);
        }
    }

    public function testDiagnosticsExposeWorkerHealthWithoutSensitiveMetadata(): void
    {
        $heartbeat = new WatchWorkerHeartbeatEntity('worker-a', 'queue-a', 'healthy', [
            'pid' => 42,
            'stage' => 'collect',
            'secret' => 'must-not-leak',
        ]);
        $heartbeats = $this->createMock(WatchWorkerHeartbeatRepositoryInterface::class);
        $heartbeats->method('getIterator')->willReturn(new ArrayIterator([$heartbeat]));
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $watches->method('countByStatus')->willReturnCallback(
            static fn(WatchStatus $status): int => $status === WatchStatus::ACTIVE ? 12 : 3,
        );
        $watches->method('countByHealth')->willReturnCallback(
            static fn(WatchHealth $health): int => $health === WatchHealth::ERROR ? 2 : 1,
        );
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $runs->method('countByStatusSince')->willReturnCallback(
            static fn(WatchRunStatus $status): int => $status === WatchRunStatus::FAILED ? 4 : 5,
        );
        $runs->method('usageSince')->willReturn(['provider_credits' => 99]);

        $summary = (new WatchDiagnosticsService(
            $watches,
            $runs,
            $heartbeats,
            new NullWatchTelemetry(),
            new WatchSchedulerHealthProbe($this->createMock(OptionRepositoryInterface::class)),
        ))->summary();

        self::assertSame(12, $summary['watches']['active']);
        self::assertSame(4, $summary['runs_24h']['failed']);
        self::assertSame('healthy', $summary['workers'][0]['health']);
        self::assertSame(['pid' => 42, 'stage' => 'collect'], $summary['workers'][0]['metadata']);
        self::assertFalse($summary['telemetry']['content_capture']);
    }

    public function testDiagnosticsClassifyFreshStaleAndMalformedSchedulerState(): void
    {
        $now = new DateTimeImmutable('2026-07-23T12:00:00Z');
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $heartbeats = $this->createMock(WatchWorkerHeartbeatRepositoryInterface::class);
        $heartbeats->method('getIterator')->willReturn(new ArrayIterator([]));

        $summaryFor = function (string $value) use ($now, $watches, $runs, $heartbeats): array {
            $options = $this->createMock(OptionRepositoryInterface::class);
            $options->method('ofKey')->willReturn(new OptionEntity(new Key('cron'), new Value($value)));

            return (new WatchDiagnosticsService(
                $watches,
                $runs,
                $heartbeats,
                new NullWatchTelemetry(),
                new WatchSchedulerHealthProbe($options),
            ))->summary($now);
        };

        $fresh = $summaryFor(json_encode(['last_run' => $now->getTimestamp() - 120], JSON_THROW_ON_ERROR));
        self::assertSame('healthy', $fresh['scheduler']['health']);
        self::assertSame(120, $fresh['scheduler']['age_seconds']);

        $stale = $summaryFor(json_encode(['last_run' => $now->getTimestamp() - 121], JSON_THROW_ON_ERROR));
        self::assertSame('stale', $stale['scheduler']['health']);

        $malformed = $summaryFor('{invalid');
        self::assertSame('missing', $malformed['scheduler']['health']);
        self::assertNull($malformed['scheduler']['last_run_at']);
    }

    public function testDiagnosticsRequireWorkersOnlyForTemporal(): void
    {
        $previous = $_ENV['WATCH_ORCHESTRATOR'] ?? null;
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $heartbeats = $this->createMock(WatchWorkerHeartbeatRepositoryInterface::class);
        $heartbeats->method('getIterator')->willReturn(new ArrayIterator([]));
        $service = new WatchDiagnosticsService(
            $watches,
            $runs,
            $heartbeats,
            new NullWatchTelemetry(),
            new WatchSchedulerHealthProbe($this->createMock(OptionRepositoryInterface::class)),
        );

        try {
            $_ENV['WATCH_ORCHESTRATOR'] = 'local';
            self::assertSame('not_required', $service->summary()['worker_health']);

            $_ENV['WATCH_ORCHESTRATOR'] = 'temporal';
            self::assertSame('unavailable', $service->summary()['worker_health']);
        } finally {
            if ($previous === null) {
                unset($_ENV['WATCH_ORCHESTRATOR']);
            } else {
                $_ENV['WATCH_ORCHESTRATOR'] = $previous;
            }
        }
    }

    public function testOtlpExporterDropsContentSecretsAndHashesIdentifiers(): void
    {
        $previous = $_ENV['WATCH_OTEL_ENDPOINT'] ?? null;
        $_ENV['WATCH_OTEL_ENDPOINT'] = 'https://otel.internal.example';
        $request = [];
        $client = new MockHttpClient(
            static function (string $method, string $url, array $options) use (&$request): MockResponse {
                $request = compact('method', 'url', 'options');
                return new MockResponse('', ['http_code' => 200]);
            }
        );
        $telemetry = new OtlpHttpWatchTelemetry($client, $this->createMock(LoggerInterface::class));

        try {
            $telemetry->trace('activity', 100, 200, [
                'stage' => 'collect',
                'watch_id' => 'watch-private-id',
                'raw_content' => 'secret evidence body',
                'api_key' => 'super-secret-key',
            ]);
        } finally {
            if ($previous === null) {
                unset($_ENV['WATCH_OTEL_ENDPOINT']);
            } else {
                $_ENV['WATCH_OTEL_ENDPOINT'] = $previous;
            }
        }

        $serialized = json_encode($request, JSON_THROW_ON_ERROR);
        self::assertSame('https://otel.internal.example/v1/traces', $request['url']);
        self::assertStringNotContainsString('watch-private-id', $serialized);
        self::assertStringNotContainsString('secret evidence body', $serialized);
        self::assertStringNotContainsString('super-secret-key', $serialized);
        self::assertStringContainsString(substr(hash('sha256', 'watch-private-id'), 0, 16), $serialized);
    }

    public function testAdminOpenApiDocumentsDiagnosticsFailureQueueAndRetry(): void
    {
        $document = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/docs/admin-openapi.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertArrayHasKey('get', $document['paths']['/watch/diagnostics']);
        self::assertArrayHasKey('get', $document['paths']['/watch/failed-runs']);
        self::assertArrayHasKey('post', $document['paths']['/watch/failed-runs/{run_id}/retry']);
    }

    /** @return array{0:WatchEntity,1:\Workspace\Domain\Entities\WorkspaceEntity} */
    private function subscribedWatch(
        int $activeCap,
        ?int $monthlyCap,
        int $sourceCap,
        bool $isEnabled = true,
    ): array {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $plan = new PlanEntity(new Title('Watch plan'), new Price(0), BillingCycle::MONTHLY);
        $plan->setConfig(new PlanConfig(['watch' => [
            'is_enabled' => $isEnabled,
            'active_watch_cap' => $activeCap,
            'monthly_provider_credit_cap' => $monthlyCap,
            'max_sources_per_run' => $sourceCap,
        ]]));
        $workspace->subscribe(new SubscriptionEntity($workspace, $plan->getSnapshot()));
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Watch', $user);
        return [new WatchEntity($workspace, $folder, $user, 'Market', WatchMode::URL), $workspace];
    }
}
