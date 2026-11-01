<?php

declare(strict_types=1);

namespace Tests\Performance\Watch;

use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use DateTimeImmutable;
use DateTimeInterface;
use Iterator;
use PHPUnit\Framework\TestCase;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Tests\Support\Fixtures;
use Watch\Application\Intelligence\WatchAlertPolicy;
use Watch\Application\Services\WatchAlertManager;
use Watch\Application\Services\WatchFeatureGate;
use Watch\Application\Services\WatchNotificationService;
use Watch\Application\Services\WatchRunAdmissionResult;
use Watch\Application\Services\WatchRunAdmissionServiceInterface;
use Watch\Application\Services\WatchRunDispatcher;
use Watch\Application\Services\WatchScheduler;
use Watch\Application\Services\WatchWorkflowLauncherInterface;
use Watch\Domain\Entities\WatchAlertEntity;
use Watch\Domain\Entities\WatchDigestEntity;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Entities\WatchSignalEntity;
use Watch\Domain\Notifications\WatchNotificationGatewayInterface;
use Watch\Domain\Notifications\WatchNotificationReceipt;
use Watch\Domain\Repositories\WatchAlertRepositoryInterface;
use Watch\Domain\Repositories\WatchDigestRepositoryInterface;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;
use Watch\Domain\ValueObjects\WatchConfiguration;
use Watch\Domain\ValueObjects\WatchHealth;
use Watch\Domain\ValueObjects\WatchMode;
use Watch\Domain\ValueObjects\WatchRunStatus;
use Watch\Domain\ValueObjects\WatchSignalAssessment;
use Watch\Domain\ValueObjects\WatchSignalDisposition;
use Watch\Domain\ValueObjects\WatchSignalEvidence;
use Watch\Domain\ValueObjects\WatchSignalSeverity;
use Watch\Domain\ValueObjects\WatchStatus;
use Watch\Infrastructure\Temporal\Execute\DeterministicWatchStageExecutor;
use Watch\Infrastructure\Temporal\Execute\ExecuteWatchInput;
use Watch\Infrastructure\Temporal\Execute\LocalWatchWorkflowRunner;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WatchScaleTest extends TestCase
{
    public function testTenThousandActiveWatchesAreScheduledOnceAndRemainStable(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $plan = new PlanEntity(
            new Title('Watch scale test'),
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
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Scale watch', $user);
        $watches = [];
        for ($index = 0; $index < 10_000; ++$index) {
            $watches[] = new WatchEntity(
                $workspace,
                $folder,
                $user,
                'Watch ' . $index,
                WatchMode::URL,
                new WatchConfiguration(frequencyMinutes: 60),
            );
        }
        $now = new DateTimeImmutable('+1 second');
        $watchRepository = new QaWatchRepository($watches, $now);
        $runRepository = new QaWatchRunRepository();
        $launcher = new QaWatchLauncher();
        $scheduler = new WatchScheduler(
            $watchRepository,
            new QaWatchAdmissionService($runRepository),
            new WatchRunDispatcher($runRepository, $launcher),
            new WatchFeatureGate(true),
        );

        $startedAt = microtime(true);
        $started = 0;
        for ($batch = 0; $batch < 10; ++$batch) {
            $result = $scheduler->dispatchDue(1000, $now);
            $started += $result->started;
            self::assertSame(0, $result->duplicates + $result->failed + $result->quotaBlocked);
        }
        $elapsedMs = (microtime(true) - $startedAt) * 1000;
        $replay = $scheduler->dispatchDue(1000, $now);

        self::assertSame(10_000, $started);
        self::assertCount(10_000, $runRepository);
        self::assertSame(10_000, $launcher->uniqueWorkflowCount());
        self::assertSame(0, $replay->examined);
        self::assertLessThan(30_000.0, $elapsedMs, 'Ten thousand watches must schedule in bounded time.');
        fwrite(STDOUT, sprintf("\nWATCH_QA scheduling_10000_ms=%.2f\n", $elapsedMs));
    }

    public function testCriticalAlertDecisionAndIdempotentDeliveryMeetLocalP95Budget(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Alert latency', $user);
        $watch = new WatchEntity($workspace, $folder, $user, 'Critical alerts', WatchMode::URL);
        $alerts = new QaWatchAlertRepository();
        $gateway = new QaWatchNotificationGateway();
        $manager = new WatchAlertManager($alerts);
        $notifications = new WatchNotificationService($alerts, new QaWatchDigestRepository(), $gateway);
        $policy = new WatchAlertPolicy();
        $latencies = [];
        $failures = 0;

        for ($index = 0; $index < 1000; ++$index) {
            $startedAt = microtime(true);
            $workflow = (new LocalWatchWorkflowRunner(new DeterministicWatchStageExecutor()))->run(
                new ExecuteWatchInput('watch-qa', 'run-' . $index, 'critical-' . $index, (new DateTimeImmutable())->format(DATE_ATOM)),
            );
            $disposition = $policy->decide(WatchSignalSeverity::CRITICAL, 0.90, 0.80, 2, false);
            $run = new WatchRunEntity($watch, 'critical-' . $index);
            $signal = new WatchSignalEntity(
                $watch,
                $run,
                'Critical evidence-backed claim ' . $index,
                new WatchSignalAssessment(WatchSignalSeverity::CRITICAL, 0.90, 0.80, 2),
                new WatchSignalEvidence(
                    hash('sha256', 'critical-signal-' . $index),
                    ['evidence:' . $index],
                ),
                $disposition,
            );
            $alert = $manager->ensureForSignal($signal);
            if (!$alert instanceof WatchAlertEntity) { ++$failures; continue; }
            $delivery = $notifications->deliverAlert($alert);
            $replay = $notifications->deliverAlert($alert);
            if ($workflow->status !== 'succeeded' || $delivery['delivered'] !== 2 || $replay['skipped'] !== 2) { ++$failures; }
            $latencies[] = (microtime(true) - $startedAt) * 1000;
        }

        sort($latencies, SORT_NUMERIC);
        $p95 = $latencies[(int) ceil(count($latencies) * 0.95) - 1];
        self::assertSame(WatchSignalDisposition::IMMEDIATE, $policy->decide(WatchSignalSeverity::CRITICAL, 0.85, 0.70, 2, false));
        self::assertSame(0, $failures);
        self::assertSame(2000, $gateway->deliveryCount());
        self::assertLessThan(250.0, $p95, 'Local alert application overhead must leave ample room in the 5-minute provider-inclusive SLO.');
        fwrite(STDOUT, sprintf("WATCH_QA critical_alert_local_p95_ms=%.2f deliveries=%d\n", $p95, $gateway->deliveryCount()));
    }
}

/** @template T of object */
abstract class QaRepository implements RepositoryInterface
{
    /** @var list<T> */
    protected array $items;
    /** @param list<T> $items */
    public function __construct(array $items = []) { $this->items = $items; }
    public function getIterator(): Iterator { yield from $this->items; }
    public function slice(int $start, int $size = 20): self { $this->items = array_slice($this->items, $start, $size); return $this; }
    public function count(): int { return count($this->items); }
    public function flush(): void {}
    public function setMaxResults(MaxResults $maxResults): static { $this->items = array_slice($this->items, 0, $maxResults->value); return $this; }
}

/** @extends QaRepository<WatchEntity> */
final class QaWatchRepository extends QaRepository implements WatchRepositoryInterface
{
    /** @param list<WatchEntity> $items */
    public function __construct(array $items, private DateTimeImmutable $now) { parent::__construct($items); }
    public function add(WatchEntity $watch): static { $this->items[] = $watch; return $this; }
    public function remove(WatchEntity $watch): static { $this->items = array_values(array_filter($this->items, static fn(WatchEntity $item): bool => $item !== $watch)); return $this; }
    public function find(Id $id): ?WatchEntity { foreach ($this->items as $watch) { if ($watch->getId()->equals($id)) { return $watch; } } return null; }
    public function findByLegacyWebMonitorId(Id $id): ?WatchEntity { foreach ($this->items as $watch) { if ($watch->getLegacyWebMonitorId()?->equals($id)) { return $watch; } } return null; }
    public function filterByFolder(WorkFolderEntity $folder): static { return $this; }
    public function dueActive(int $limit = 100): Iterator
    {
        $yielded = 0;
        foreach ($this->items as $watch) {
            if ($watch->getStatus() !== WatchStatus::ACTIVE || $watch->getNextRunAt() === null || $watch->getNextRunAt() > $this->now) { continue; }
            yield $watch;
            if (++$yielded >= $limit) { return; }
        }
    }
    public function dueDigests(DateTimeImmutable $now, int $limit = 100): Iterator { yield from []; }
    public function countActiveByWorkspace(WorkspaceEntity $workspace): int { return count(array_filter($this->items, static fn(WatchEntity $watch): bool => $watch->getWorkspace() === $workspace && $watch->getStatus() === WatchStatus::ACTIVE)); }
    public function countByStatus(WatchStatus $status): int { return count(array_filter($this->items, static fn(WatchEntity $watch): bool => $watch->getStatus() === $status)); }
    public function countByHealth(WatchHealth $health): int { return count(array_filter($this->items, static fn(WatchEntity $watch): bool => $watch->getHealth() === $health)); }
}

/** @extends QaRepository<WatchRunEntity> */
final class QaWatchRunRepository extends QaRepository implements WatchRunRepositoryInterface
{
    /** @var array<string,WatchRunEntity> */ private array $idempotency = [];
    public function add(WatchRunEntity $run): static { $this->items[] = $run; $this->idempotency[(string) $run->getWatch()->getId() . ':' . $run->getIdempotencyKey()] = $run; return $this; }
    public function find(Id $id): ?WatchRunEntity { foreach ($this->items as $run) { if ($run->getId()->equals($id)) { return $run; } } return null; }
    public function findByIdempotencyKey(WatchEntity $watch, string $key): ?WatchRunEntity { return $this->idempotency[(string) $watch->getId() . ':' . $key] ?? null; }
    public function filterByWatch(WatchEntity $watch): static { return $this; }
    public function failedOrPartial(int $limit = 100): Iterator { yield from []; }
    public function pipelineArtifactsExpiredBefore(DateTimeImmutable $before, int $limit = 100): Iterator { yield from []; }
    public function usageSince(DateTimeImmutable $since, ?WorkspaceEntity $workspace = null): array { return ['provider_requests' => 0, 'provider_credits' => 0, 'provider_duration_ms' => 0]; }
    public function countByStatusSince(WatchRunStatus $status, DateTimeImmutable $since): int { return 0; }
}

final readonly class QaWatchAdmissionService implements WatchRunAdmissionServiceInterface
{
    public function __construct(private QaWatchRunRepository $runs)
    {
    }

    public function admit(
        WatchEntity $watch,
        string $idempotencyKey,
        string $trigger,
        string $workflowId,
        ?DateTimeImmutable $now = null,
    ): WatchRunAdmissionResult {
        $existing = $this->runs->findByIdempotencyKey($watch, $idempotencyKey);
        if ($existing !== null) {
            return new WatchRunAdmissionResult(WatchRunAdmissionResult::EXISTING, $existing);
        }
        $run = new WatchRunEntity($watch, $idempotencyKey, $trigger, $workflowId);
        $this->runs->add($run)->flush();
        return new WatchRunAdmissionResult(
            WatchRunAdmissionResult::CREATED,
            $run,
            launchDirective: WatchRunAdmissionResult::LAUNCH,
        );
    }

    public function recoverExpiredReservations(
        ?DateTimeImmutable $now = null,
        int $limit = 100,
    ): array {
        return [];
    }
}

final class QaWatchLauncher implements WatchWorkflowLauncherInterface
{
    public function hasStarted(string $workflowId): bool
    {
        return false;
    }

    public function isRunning(string $workflowId): bool
    {
        return false;
    }

    /** @var array<string,true> */ private array $workflows = [];
    public function start(WatchEntity $watch, WatchRunEntity $run): string { $id = (string) $run->getWorkflowId(); $this->workflows[$id] = true; return $id; }
    public function cancel(string $workflowId): void {}
    public function uniqueWorkflowCount(): int { return count($this->workflows); }
}

/** @extends QaRepository<WatchAlertEntity> */
final class QaWatchAlertRepository extends QaRepository implements WatchAlertRepositoryInterface
{
    public function add(WatchAlertEntity $alert): static { $this->items[] = $alert; return $this; }
    public function find(Id $id): ?WatchAlertEntity { foreach ($this->items as $alert) { if ($alert->getId()->equals($id)) { return $alert; } } return null; }
    public function findBySignal(WatchSignalEntity $signal): ?WatchAlertEntity { foreach ($this->items as $alert) { if ($alert->getSignal() === $signal) { return $alert; } } return null; }
    public function findActiveSemantic(WatchEntity $watch, string $semanticKey, DateTimeInterface $at): ?WatchAlertEntity { foreach ($this->items as $alert) { if ($alert->getWatch() === $watch && $alert->getSemanticKey() === $semanticKey && $alert->getDedupUntil() >= $at) { return $alert; } } return null; }
    public function filterByWatch(WatchEntity $watch): static { return $this; }
    public function filterByRun(WatchRunEntity $run): static { return $this; }
    public function pendingDelivery(int $limit = 100): Iterator { yield from []; }
}

/** @extends QaRepository<WatchDigestEntity> */
final class QaWatchDigestRepository extends QaRepository implements WatchDigestRepositoryInterface
{
    public function add(WatchDigestEntity $digest): static { $this->items[] = $digest; return $this; }
    public function find(Id $id): ?WatchDigestEntity { return null; }
    public function findWindow(WatchEntity $watch, DateTimeInterface $start, DateTimeInterface $end): ?WatchDigestEntity { return null; }
    public function filterByWatch(WatchEntity $watch): static { return $this; }
    public function pendingDelivery(int $limit = 100): Iterator { yield from []; }
}

final class QaWatchNotificationGateway implements WatchNotificationGatewayInterface
{
    /** @var array<string,true> */ private array $deliveries = [];
    public function deliverAlert(WatchAlertEntity $alert, string $channel, string $idempotencyKey): WatchNotificationReceipt { $this->deliveries[$idempotencyKey] = true; return new WatchNotificationReceipt('qa:' . $channel); }
    /** @param non-empty-list<WatchAlertEntity> $alerts */
    public function deliverAlertBatch(array $alerts, string $idempotencyKey): WatchNotificationReceipt { $this->deliveries[$idempotencyKey] = true; return new WatchNotificationReceipt('qa:email:batch'); }
    public function deliverDigest(WatchDigestEntity $digest, string $channel, string $idempotencyKey): WatchNotificationReceipt { throw new \LogicException('Digest delivery is outside this probe.'); }
    public function deliveryCount(): int { return count($this->deliveries); }
}
