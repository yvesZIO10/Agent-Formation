<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Operations;

use ArrayIterator;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use DateTimeImmutable;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Fixtures;
use Tests\Support\ImmediateWatchQuotaTransaction;
use Watch\Application\Services\WatchQuotaPolicy;
use Watch\Application\Services\WatchQuotaTransactionInterface;
use Watch\Application\Services\WatchRunAdmissionResult;
use Watch\Application\Services\WatchRunAdmissionService;
use Watch\Application\Services\WatchRunCreditEstimator;
use Watch\Application\Services\WatchRunCreditEstimatorInterface;
use Watch\Application\Services\WatchRunQuotaStoreInterface;
use Watch\Application\Services\WatchRunRecoveryService;
use Watch\Application\Services\WatchWorkflowLauncherInterface;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Providers\WatchCollectionProviderInterface;
use Watch\Domain\Providers\WatchDiscoveryProviderInterface;
use Watch\Domain\Providers\WatchProviderRegistryInterface;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;
use Watch\Domain\Repositories\WatchSourceRepositoryInterface;
use Watch\Domain\ValueObjects\WatchConfiguration;
use Watch\Domain\ValueObjects\WatchMode;
use Watch\Domain\ValueObjects\WatchRunStatus;
use Watch\Infrastructure\Repositories\DoctrineOrm\DoctrineWatchQuotaTransaction;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class WatchRunAdmissionServiceTest extends TestCase
{
    public function testAdmissionReservesTheWholeEstimatedRunBeforeLaunch(): void
    {
        [$watch] = $this->subscribedWatch(10);
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $runs->method('findByIdempotencyKey')->willReturn(null);
        $captured = null;
        $runs->expects(self::once())->method('add')->willReturnCallback(
            function (WatchRunEntity $run) use ($runs, &$captured): WatchRunRepositoryInterface {
                $captured = $run;
                return $runs;
            },
        );
        $runs->expects(self::once())->method('flush');

        $estimator = $this->createMock(WatchRunCreditEstimatorInterface::class);
        $estimator->method('estimateMaximumCredits')->with($watch)->willReturn(5.0);
        $service = $this->service($runs, $estimator, ['reserved' => 2.0, 'committed' => 3.0]);

        $result = $service->admit(
            $watch,
            'scheduled:2026-07-29T10:00:00Z',
            'scheduled',
            'workflow-one',
            new DateTimeImmutable('2026-07-29T10:00:00Z'),
        );

        self::assertSame(WatchRunAdmissionResult::CREATED, $result->status);
        self::assertTrue($result->shouldLaunch);
        self::assertSame($captured, $result->run);
        self::assertSame(5.0, $captured?->getProviderCreditsReserved());
        self::assertSame(WatchRunEntity::QUOTA_RESERVED, $captured?->getQuotaStatus());
        self::assertSame(0.0, $result->remaining);
    }

    public function testAdmissionRejectsTheEntireRunWhenItsEstimateDoesNotFit(): void
    {
        [$watch] = $this->subscribedWatch(10);
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $runs->method('findByIdempotencyKey')->willReturn(null);
        $runs->expects(self::never())->method('add');
        $runs->expects(self::never())->method('flush');

        $estimator = $this->createMock(WatchRunCreditEstimatorInterface::class);
        $estimator->method('estimateMaximumCredits')->willReturn(5.0);

        $result = $this->service(
            $runs,
            $estimator,
            ['reserved' => 4.0, 'committed' => 3.0],
        )->admit(
            $watch,
            'manual:blocked',
            'manual',
            'workflow-blocked',
            new DateTimeImmutable('2026-07-29T10:00:00Z'),
        );

        self::assertSame(WatchRunAdmissionResult::QUOTA_BLOCKED, $result->status);
        self::assertFalse($result->shouldLaunch);
        self::assertSame(5.0, $result->required);
        self::assertSame(3.0, $result->remaining);
        self::assertSame('2026-08-01T00:00:00+00:00', $result->resetsAt?->format(DATE_ATOM));
    }

    public function testTerminalRunSettlesActualUsageAndReleasesUnusedReservation(): void
    {
        [$watch] = $this->subscribedWatch(10);
        $run = new WatchRunEntity($watch, 'quota-settlement');
        $run->reserveQuota(
            8,
            new DateTimeImmutable('2026-07-01T00:00:00Z'),
            new DateTimeImmutable('2026-07-29T13:00:00Z'),
        );

        $run->complete(WatchRunStatus::SUCCEEDED, ['provider_credits' => 3]);

        self::assertSame(0.0, $run->getProviderCreditsReserved());
        self::assertSame(3.0, $run->getProviderCreditsCommitted());
        self::assertSame(WatchRunEntity::QUOTA_SETTLED, $run->getQuotaStatus());
        self::assertNotNull($run->getQuotaSettledAt());
    }

    public function testPendingRunCommittedBeforeLaunchIsReturnedForIdempotentRecovery(): void
    {
        [$watch] = $this->subscribedWatch(10);
        $run = new WatchRunEntity($watch, 'scheduled:crash-before-start', 'scheduled', 'workflow-crash');
        $run->reserveQuota(
            5,
            new DateTimeImmutable('2026-07-01T00:00:00Z'),
            new DateTimeImmutable('2026-07-29T13:00:00Z'),
        );
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $runs->method('findByIdempotencyKey')->willReturn($run);
        $estimator = $this->createMock(WatchRunCreditEstimatorInterface::class);
        $estimator->expects(self::never())->method('estimateMaximumCredits');

        $result = $this->service($runs, $estimator, ['reserved' => 5.0, 'committed' => 0.0])
            ->admit(
                $watch,
                $run->getIdempotencyKey(),
                'scheduled',
                (string) $run->getWorkflowId(),
                new DateTimeImmutable('2026-07-29T10:00:00Z'),
            );

        self::assertSame($run, $result->run);
        self::assertSame(WatchRunAdmissionResult::EXISTING, $result->status);
        self::assertTrue($result->shouldLaunch);
        self::assertSame(5.0, $run->getProviderCreditsReserved());
    }

    public function testExpiredLaunchConfirmedNotStartedIsReadmittedWithFreshReservation(): void
    {
        [$watch] = $this->subscribedWatch(10);
        $run = new WatchRunEntity($watch, 'scheduled:not-started', 'scheduled', 'workflow-not-started');
        $run->reserveQuota(
            8,
            new DateTimeImmutable('2026-07-01T00:00:00Z'),
            new DateTimeImmutable('2026-07-29T10:00:00Z'),
        )->beginLaunch(new DateTimeImmutable('2026-07-29T09:00:00Z'));
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $runs->method('findByIdempotencyKey')->willReturn($run);
        $estimator = $this->createMock(WatchRunCreditEstimatorInterface::class);
        $estimator->method('estimateMaximumCredits')->willReturn(5.0);
        $launcher = $this->createMock(WatchWorkflowLauncherInterface::class);
        $launcher->expects(self::once())
            ->method('hasStarted')
            ->with('workflow-not-started')
            ->willReturn(false);

        $service = $this->service(
            $runs,
            $estimator,
            ['reserved' => 0.0, 'committed' => 0.0],
            [$run],
            $launcher,
        );
        $recoverable = $service->recoverExpiredReservations(
            new DateTimeImmutable('2026-07-29T11:00:00Z'),
        );

        self::assertSame([$run], $recoverable);
        self::assertSame(WatchRunStatus::LAUNCHING, $run->getStatus());
        self::assertSame(0.0, $run->getProviderCreditsReserved());
        self::assertSame(WatchRunEntity::QUOTA_RELEASED, $run->getQuotaStatus());

        $admission = $service->admit(
            $watch,
            $run->getIdempotencyKey(),
            $run->getTrigger(),
            (string) $run->getWorkflowId(),
            new DateTimeImmutable('2026-07-29T11:00:00Z'),
        );

        self::assertTrue($admission->shouldLaunch);
        self::assertSame(5.0, $run->getProviderCreditsReserved());
        self::assertSame(0.0, $run->getProviderCreditsCommitted());
        self::assertSame(WatchRunEntity::QUOTA_RESERVED, $run->getQuotaStatus());
    }

    public function testExpiredLaunchAlreadyStartedSettlesAndIsNeverRelaunched(): void
    {
        [$watch] = $this->subscribedWatch(10);
        $run = new WatchRunEntity($watch, 'scheduled:started', 'scheduled', 'workflow-started');
        $run->reserveQuota(
            8,
            new DateTimeImmutable('2026-07-01T00:00:00Z'),
            new DateTimeImmutable('2026-07-29T10:00:00Z'),
        )->beginLaunch(new DateTimeImmutable('2026-07-29T09:00:00Z'));
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $estimator = $this->createMock(WatchRunCreditEstimatorInterface::class);
        $estimator->expects(self::never())->method('estimateMaximumCredits');
        $launcher = $this->createMock(WatchWorkflowLauncherInterface::class);
        $launcher->expects(self::once())
            ->method('hasStarted')
            ->with('workflow-started')
            ->willReturn(true);
        $launcher->expects(self::once())
            ->method('isRunning')
            ->with('workflow-started')
            ->willReturn(false);

        $recoverable = $this->service(
            $runs,
            $estimator,
            ['reserved' => 8.0, 'committed' => 0.0],
            [$run],
            $launcher,
        )->recoverExpiredReservations(new DateTimeImmutable('2026-07-29T11:00:00Z'));

        self::assertSame([], $recoverable);
        self::assertSame(WatchRunStatus::FAILED, $run->getStatus());
        self::assertSame(0.0, $run->getProviderCreditsReserved());
        self::assertSame(8.0, $run->getProviderCreditsCommitted());
        self::assertSame(WatchRunEntity::QUOTA_SETTLED, $run->getQuotaStatus());
    }

    public function testExpiredLaunchStillRunningExtendsReservationWithoutFailingTheRun(): void
    {
        [$watch] = $this->subscribedWatch(10);
        $run = new WatchRunEntity($watch, 'scheduled:running', 'scheduled', 'workflow-running');
        $run->reserveQuota(
            8,
            new DateTimeImmutable('2026-07-01T00:00:00Z'),
            new DateTimeImmutable('2026-07-29T10:00:00Z'),
        )->beginLaunch(new DateTimeImmutable('2026-07-29T09:00:00Z'));
        $launcher = $this->createMock(WatchWorkflowLauncherInterface::class);
        $launcher->method('hasStarted')->willReturn(true);
        $launcher->method('isRunning')->willReturn(true);

        $recoverable = $this->service(
            $this->createMock(WatchRunRepositoryInterface::class),
            $this->createMock(WatchRunCreditEstimatorInterface::class),
            ['reserved' => 8.0, 'committed' => 0.0],
            [$run],
            $launcher,
        )->recoverExpiredReservations(new DateTimeImmutable('2026-07-29T11:00:00Z'));

        self::assertSame([], $recoverable);
        self::assertSame(WatchRunStatus::LAUNCHING, $run->getStatus());
        self::assertSame(WatchRunEntity::QUOTA_RESERVED, $run->getQuotaStatus());
        self::assertSame(8.0, $run->getProviderCreditsReserved());
        self::assertSame(
            '2026-07-29T14:00:00+00:00',
            $run->getQuotaExpiresAt()?->format(DATE_ATOM),
        );
        self::assertNull($run->getCompletedAt());
    }

    public function testExpiredRunningWorkflowIsFailedInsteadOfBeingLeftRunningForever(): void
    {
        [$watch] = $this->subscribedWatch(10);
        $run = new WatchRunEntity($watch, 'interrupted', 'scheduled', 'workflow-interrupted');
        $run->reserveQuota(8, new DateTimeImmutable('2026-07-01'), new DateTimeImmutable('2026-07-29T10:00:00Z'))->start();
        $launcher = $this->createMock(WatchWorkflowLauncherInterface::class);
        $launcher->expects(self::once())->method('isRunning')->willReturn(false);
        $recoverable = $this->service(
            $this->createMock(WatchRunRepositoryInterface::class),
            $this->createMock(WatchRunCreditEstimatorInterface::class),
            ['reserved' => 8.0, 'committed' => 0.0], [$run], $launcher,
        )->recoverExpiredReservations(new DateTimeImmutable('2026-07-29T11:00:00Z'));
        self::assertSame([], $recoverable);
        self::assertSame(WatchRunStatus::FAILED, $run->getStatus());
        self::assertNotNull($run->getCompletedAt());
        self::assertSame('workflow_interrupted', $run->getErrors()[0]['code']);
        self::assertSame(8.0, $run->getProviderCreditsCommitted());
    }

    public function testExpiredRunningWorkflowKeepsItsBudgetWhenEngineCannotBeReached(): void
    {
        [$watch] = $this->subscribedWatch(10);
        $run = new WatchRunEntity($watch, 'unreachable', 'scheduled', 'workflow-unreachable');
        $run->reserveQuota(8, new DateTimeImmutable('2026-07-01'), new DateTimeImmutable('2026-07-29T10:00:00Z'))->start();
        $launcher = $this->createMock(WatchWorkflowLauncherInterface::class);
        $launcher->method('isRunning')->willThrowException(new RuntimeException('offline'));
        $this->service(
            $this->createMock(WatchRunRepositoryInterface::class),
            $this->createMock(WatchRunCreditEstimatorInterface::class),
            ['reserved' => 8.0, 'committed' => 0.0], [$run], $launcher,
        )->recoverExpiredReservations(new DateTimeImmutable('2026-07-29T11:00:00Z'));
        self::assertSame(WatchRunStatus::RUNNING, $run->getStatus());
        self::assertNull($run->getCompletedAt());
        self::assertSame(8.0, $run->getProviderCreditsReserved());
        self::assertSame('2026-07-29T14:00:00+00:00', $run->getQuotaExpiresAt()?->format(DATE_ATOM));
    }

    public function testUnrelatedUniqueConstraintViolationIsNeverConvertedToExisting(): void
    {
        [$watch] = $this->subscribedWatch(10);
        $error = $this->uniqueViolation("Duplicate entry for key 'UNIQ_WATCH_RUN_WORKFLOW'");
        $transaction = $this->createMock(WatchQuotaTransactionInterface::class);
        $transaction->method('forWatch')->willThrowException($error);
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $runs->expects(self::never())->method('findByIdempotencyKey');
        $service = $this->serviceWithTransaction($transaction, $runs);

        $this->expectExceptionObject($error);
        $service->admit($watch, 'manual:key', 'manual', 'duplicate-workflow');
    }

    public function testOnlyIdempotencyConstraintViolationResolvesTheExistingRun(): void
    {
        [$watch] = $this->subscribedWatch(10);
        $run = new WatchRunEntity($watch, 'manual:key', 'manual', 'workflow-existing');
        $error = $this->uniqueViolation("Duplicate entry for key 'UNIQ_WATCH_RUN_IDEMPOTENCY'");
        $transaction = $this->createMock(WatchQuotaTransactionInterface::class);
        $transaction->method('forWatch')->willThrowException($error);
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $runs->method('findByIdempotencyKey')->willReturn($run);

        $result = $this->serviceWithTransaction($transaction, $runs)
            ->admit($watch, 'manual:key', 'manual', 'workflow-existing');

        self::assertSame($run, $result->run);
        self::assertTrue($result->shouldLaunch);
    }

    public function testProviderBoundCoversEveryTemporalActivityAttempt(): void
    {
        [$watch] = $this->subscribedWatch(100);
        $sources = $this->createMock(WatchSourceRepositoryInterface::class);
        $sources->method('countActiveCollectableSourcesByWatch')->with($watch)->willReturn(3);
        $collection = $this->createMock(WatchCollectionProviderInterface::class);
        $collection->method('maximumCollectionCredits')->willReturn(2);
        $discovery = $this->createMock(WatchDiscoveryProviderInterface::class);
        $discovery->method('maximumDiscoveryCredits')->willReturn(3);
        $providers = $this->createMock(WatchProviderRegistryInterface::class);
        $providers->method('collection')->willReturn($collection);
        $providers->method('discovery')->willReturn($discovery);
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $quotas = new WatchQuotaPolicy($watches, new ImmediateWatchQuotaTransaction());
        $estimator = new WatchRunCreditEstimator($sources, $providers, $quotas);

        self::assertSame(30.0, $estimator->estimateMaximumCredits($watch));
    }

    public function testTopicBoundUsesPreferredDiscoveryProviderAndRequestedResultLimit(): void
    {
        [$watch] = $this->subscribedWatch(
            100,
            WatchMode::TOPIC,
            ['discovery_provider' => ' Firecrawl '],
        );
        $sources = $this->createMock(WatchSourceRepositoryInterface::class);
        $sources->expects(self::never())->method('countActiveCollectableSourcesByWatch');
        $collection = $this->createMock(WatchCollectionProviderInterface::class);
        $collection->method('maximumCollectionCredits')->willReturn(2);
        $discovery = $this->createMock(WatchDiscoveryProviderInterface::class);
        $discovery->expects(self::once())
            ->method('maximumDiscoveryCredits')
            ->with(5)
            ->willReturn(3);
        $providers = $this->createMock(WatchProviderRegistryInterface::class);
        $providers->method('collection')->willReturn($collection);
        $providers->expects(self::once())
            ->method('discovery')
            ->with(' Firecrawl ')
            ->willReturn($discovery);
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $estimator = new WatchRunCreditEstimator(
            $sources,
            $providers,
            new WatchQuotaPolicy($watches, new ImmediateWatchQuotaTransaction()),
        );

        self::assertSame(65.0, $estimator->estimateMaximumCredits($watch));
    }

    private function service(
        WatchRunRepositoryInterface $runs,
        WatchRunCreditEstimatorInterface $estimator,
        array $usage,
        array $expired = [],
        ?WatchWorkflowLauncherInterface $launcher = null,
    ): WatchRunAdmissionService {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE workspace (id BLOB NOT NULL PRIMARY KEY)');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $transaction = new DoctrineWatchQuotaTransaction($entityManager);
        $quotas = new WatchQuotaPolicy($watches, $transaction);
        $quotaStore = $this->createMock(WatchRunQuotaStoreInterface::class);
        $quotaStore->method('usageForPeriod')->willReturn($usage);
        $quotaStore->method('expiredReservations')->willReturn(new ArrayIterator($expired));
        $launcher ??= $this->createMock(WatchWorkflowLauncherInterface::class);
        $launcher->method('hasStarted')->willReturn(false);
        $recovery = new WatchRunRecoveryService($transaction, $runs, $quotaStore, $launcher);
        return new WatchRunAdmissionService(
            $transaction,
            $runs,
            $quotaStore,
            $estimator,
            $quotas,
            $recovery,
        );
    }

    private function serviceWithTransaction(
        WatchQuotaTransactionInterface $transaction,
        WatchRunRepositoryInterface $runs,
    ): WatchRunAdmissionService {
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $launcher = $this->createMock(WatchWorkflowLauncherInterface::class);
        $launcher->method('hasStarted')->willReturn(false);
        $quotaStore = $this->createMock(WatchRunQuotaStoreInterface::class);
        return new WatchRunAdmissionService(
            $transaction,
            $runs,
            $quotaStore,
            $this->createMock(WatchRunCreditEstimatorInterface::class),
            new WatchQuotaPolicy($watches, $transaction),
            new WatchRunRecoveryService($transaction, $runs, $quotaStore, $launcher),
        );
    }

    private function uniqueViolation(string $message): UniqueConstraintViolationException
    {
        $driver = new class ($message) extends RuntimeException implements DriverException {
            public function getSQLState(): ?string
            {
                return '23000';
            }
        };

        return new UniqueConstraintViolationException($driver, null);
    }

    /** @return array{WatchEntity} */
    private function subscribedWatch(
        int $monthlyCap,
        WatchMode $mode = WatchMode::URL,
        array $config = [],
    ): array {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $plan = new PlanEntity(new Title('Watch plan'), new Price(0), BillingCycle::MONTHLY);
        $plan->setConfig(new PlanConfig(['watch' => [
            'active_watch_cap' => 10,
            'monthly_provider_credit_cap' => $monthlyCap,
            'max_sources_per_run' => 5,
        ]]));
        $workspace->subscribe(new SubscriptionEntity($workspace, $plan->getSnapshot()));
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Watch', $user);
        return [new WatchEntity(
            $workspace,
            $folder,
            $user,
            'Market',
            $mode,
            new WatchConfiguration(
                topic: $mode === WatchMode::URL ? null : 'market signals',
                provider: $config,
            ),
        )];
    }
}
