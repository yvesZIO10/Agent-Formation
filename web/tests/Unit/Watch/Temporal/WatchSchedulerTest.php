<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Temporal;

use ArrayIterator;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Fixtures;
use Watch\Application\Services\WatchRunAdmissionResult;
use Watch\Application\Services\WatchRunAdmissionServiceInterface;
use Watch\Application\Services\WatchRunDispatcher;
use Watch\Application\Services\WatchScheduler;
use Watch\Application\Services\WatchFeatureGate;
use Watch\Application\Services\WatchWorkflowAlreadyStartedException;
use Watch\Application\Services\WatchWorkflowLauncherInterface;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;
use Watch\Domain\ValueObjects\WatchHealth;
use Watch\Domain\ValueObjects\WatchMode;
use Watch\Domain\ValueObjects\WatchRunStatus;
use Watch\Domain\ValueObjects\WatchStatus;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class WatchSchedulerTest extends TestCase
{
    public function testSchedulerCreatesOneIdempotentRunAndDispatchesIt(): void
    {
        $watch = $this->watch();
        $run = new WatchRunEntity($watch, 'scheduled');
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $watches->method('dueActive')->willReturn(new ArrayIterator([$watch]));
        $watches->expects(self::once())->method('flush');
        $admission = $this->createMock(WatchRunAdmissionServiceInterface::class);
        $admission->method('recoverExpiredReservations')->willReturn([]);
        $admission->method('admit')->willReturn(new WatchRunAdmissionResult(
            WatchRunAdmissionResult::CREATED,
            $run,
            launchDirective: WatchRunAdmissionResult::LAUNCH,
        ));
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $runs->expects(self::exactly(2))->method('flush');
        $launcher = $this->createMock(WatchWorkflowLauncherInterface::class);
        $launcher->expects(self::once())->method('start')->willReturn('workflow-1');

        $result = (new WatchScheduler(
            $watches,
            $admission,
            new WatchRunDispatcher($runs, $launcher),
            new WatchFeatureGate(true),
        ))
            ->dispatchDue(100, new DateTimeImmutable('2026-07-22T12:00:00Z'));
        self::assertSame(1, $result->started);
        self::assertSame(0, $result->duplicates);
        self::assertNotNull($watch->getNextRunAt());
    }

    public function testExistingIdempotencyKeyPreventsDoubleDispatch(): void
    {
        $watch = $this->watch();
        $existing = new WatchRunEntity($watch, 'existing');
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $watches->method('dueActive')->willReturn(new ArrayIterator([$watch]));
        $watches->expects(self::once())->method('flush');
        $admission = $this->createMock(WatchRunAdmissionServiceInterface::class);
        $admission->method('recoverExpiredReservations')->willReturn([]);
        $admission->method('admit')->willReturn(new WatchRunAdmissionResult(
            WatchRunAdmissionResult::EXISTING,
            $existing,
        ));
        $dispatcher = $this->createMock(\Watch\Application\Services\WatchRunDispatcherInterface::class);
        $dispatcher->expects(self::never())->method('launch');

        $result = (new WatchScheduler(
            $watches,
            $admission,
            $dispatcher,
            new WatchFeatureGate(true),
        ))->dispatchDue();
        self::assertSame(1, $result->duplicates);
    }

    public function testUnentitledWorkspaceNeverReachesAdmissionOrProvider(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Disabled watch',
            $user,
        );
        $watch = new WatchEntity(
            $workspace,
            $folder,
            $user,
            'Disabled',
            WatchMode::URL,
        );
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $watches->method('dueActive')->willReturn(new ArrayIterator([$watch]));
        $watches->expects(self::once())->method('flush');
        $admission = $this->createMock(
            WatchRunAdmissionServiceInterface::class,
        );
        $admission->method('recoverExpiredReservations')->willReturn([]);
        $admission->expects(self::never())->method('admit');
        $dispatcher = $this->createMock(
            \Watch\Application\Services\WatchRunDispatcherInterface::class,
        );
        $dispatcher->expects(self::never())->method('launch');

        $result = (new WatchScheduler(
            $watches,
            $admission,
            $dispatcher,
            new WatchFeatureGate(true),
        ))->dispatchDue(now: new DateTimeImmutable('2026-07-22T12:00:00Z'));

        self::assertSame(0, $result->started);
        self::assertSame(
            'watch_feature_disabled',
            $result->errors[0]['code'],
        );
        self::assertNotNull($watch->getNextRunAt());
    }

    public function testLaunchFailureKeepsWatchActiveAndMarksTechnicalHealth(): void
    {
        $watch = $this->watch();
        $captured = new WatchRunEntity($watch, 'scheduled-failure');
        $captured->reserveQuota(
            5,
            new DateTimeImmutable('2026-07-01T00:00:00Z'),
            new DateTimeImmutable('2026-08-01T00:00:00Z'),
        );
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $watches->method('dueActive')->willReturn(new ArrayIterator([$watch]));
        $watches->expects(self::once())->method('flush');
        $admission = $this->createMock(WatchRunAdmissionServiceInterface::class);
        $admission->method('recoverExpiredReservations')->willReturn([]);
        $admission->method('admit')->willReturn(new WatchRunAdmissionResult(
            WatchRunAdmissionResult::CREATED,
            $captured,
            launchDirective: WatchRunAdmissionResult::LAUNCH,
        ));
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $runs->expects(self::exactly(2))->method('flush');
        $launcher = $this->createMock(WatchWorkflowLauncherInterface::class);
        $launcher->method('start')->willThrowException(new RuntimeException('Temporal unavailable'));

        $result = (new WatchScheduler(
            $watches,
            $admission,
            new WatchRunDispatcher($runs, $launcher),
            new WatchFeatureGate(true),
        ))->dispatchDue();
        self::assertSame(1, $result->failed);
        self::assertSame(WatchStatus::ACTIVE, $watch->getStatus());
        self::assertSame(WatchHealth::DEGRADED, $watch->getHealth());
        self::assertInstanceOf(WatchRunEntity::class, $captured);
        self::assertSame(WatchRunStatus::LAUNCHING, $captured->getStatus());
        self::assertSame(5.0, $captured->getProviderCreditsReserved());
        self::assertSame(WatchRunEntity::QUOTA_RESERVED, $captured->getQuotaStatus());
        $errors = json_encode($captured->getErrors(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('Temporal unavailable', $errors);
    }

    public function testAlreadyStartedWorkflowIsAnIdempotentDispatchSuccess(): void
    {
        $watch = $this->watch();
        $run = new WatchRunEntity($watch, 'scheduled-already-started');
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $watches->method('dueActive')->willReturn(new ArrayIterator([$watch]));
        $watches->expects(self::once())->method('flush');
        $admission = $this->createMock(WatchRunAdmissionServiceInterface::class);
        $admission->method('recoverExpiredReservations')->willReturn([]);
        $admission->method('admit')->willReturn(new WatchRunAdmissionResult(
            WatchRunAdmissionResult::EXISTING,
            $run,
            WatchRunAdmissionResult::LAUNCH,
        ));
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $runs->expects(self::exactly(2))->method('flush');
        $launcher = $this->createMock(WatchWorkflowLauncherInterface::class);
        $launcher->method('start')->willThrowException(
            new WatchWorkflowAlreadyStartedException('already started'),
        );

        $result = (new WatchScheduler(
            $watches,
            $admission,
            new WatchRunDispatcher($runs, $launcher),
            new WatchFeatureGate(true),
        ))->dispatchDue(now: new DateTimeImmutable('2026-07-22T12:00:00Z'));

        self::assertSame(1, $result->started);
        self::assertSame(0, $result->failed);
        self::assertSame(WatchRunStatus::LAUNCHING, $run->getStatus());
        self::assertNotNull($watch->getNextRunAt());
    }

    private function watch(): WatchEntity
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $plan = new PlanEntity(
            new Title('Watch scheduler test'),
            new Price(0),
            BillingCycle::MONTHLY,
        );
        $plan->setConfig(new PlanConfig([
            'watch' => ['is_enabled' => true],
        ]));
        $workspace->subscribe(new SubscriptionEntity(
            $workspace,
            $plan->getSnapshot(),
        ));
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $user);
        return new WatchEntity($workspace, $folder, $user, 'Market', WatchMode::URL);
    }
}
