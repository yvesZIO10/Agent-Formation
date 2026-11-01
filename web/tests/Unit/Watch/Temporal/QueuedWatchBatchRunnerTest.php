<?php
declare(strict_types=1);
namespace Tests\Unit\Watch\Temporal;

use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;
use Watch\Domain\Services\EvidenceStorageInterface;
use Watch\Domain\ValueObjects\WatchMode;
use Watch\Domain\ValueObjects\WatchRunStatus;
use Watch\Infrastructure\Temporal\Execute\QueuedWatchBatchRunner;
use Watch\Infrastructure\Temporal\Execute\WatchPipelineArtifactStore;
use Watch\Infrastructure\Temporal\Execute\WatchPipelineStage;
use Watch\Infrastructure\Temporal\Execute\WatchPipelineStageExecutorInterface;
use Watch\Infrastructure\Temporal\Execute\WatchStageContext;
use Watch\Infrastructure\Temporal\Execute\WatchStageState;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class QueuedWatchBatchRunnerTest extends TestCase
{
    public function testSeparatePassesRestoreCompletedStagesWithoutRepeatingProviderCalls(): void
    {
        [$run, $context] = $this->fixture();
        $calls = [];
        $executor = $this->createMock(WatchPipelineStageExecutorInterface::class);
        $executor->method('execute')->willReturnCallback(function (string $stage, WatchStageState $state) use (&$calls, $context, $run): WatchStageState {
            $calls[] = $stage;
            if ($stage === WatchPipelineStage::DELIVER) {
                $run->complete(WatchRunStatus::SUCCEEDED, $state->usage);
            }
            return $context->complete($state, $stage, usage: ['provider_credits' => 1]);
        });
        foreach (WatchPipelineStage::ORDER as $index => $stage) {
            // A fresh runner models distinct cron processes; only artifacts persist.
            (new QueuedWatchBatchRunner($context, $executor))->advance($run);
            self::assertCount($index + 1, $calls);
            self::assertSame(1, $run->queuedStageAttempts($stage));
        }
        (new QueuedWatchBatchRunner($context, $executor))->advance($run);
        self::assertSame(WatchPipelineStage::ORDER, $calls);
        self::assertSame(WatchRunStatus::SUCCEEDED, $run->getStatus());
        self::assertSame([], $run->getErrors());
        self::assertSame(9.0, (float) $run->getUsage()['provider_credits']);
    }

    public function testInterruptedStepIsRetriedThreeTimesThenFailsWithoutASecondReservation(): void
    {
        [$run, $context] = $this->fixture();
        $executor = $this->createMock(WatchPipelineStageExecutorInterface::class);
        $executor->expects(self::exactly(3))->method('execute')->willThrowException(new \RuntimeException('simulated process interruption'));
        for ($attempt = 1; $attempt <= 3; ++$attempt) {
            try {
                (new QueuedWatchBatchRunner($context, $executor))->advance($run);
                self::fail('The interruption must remain visible to the processor.');
            } catch (\RuntimeException) {
                self::assertSame($attempt, $run->queuedStageAttempts(WatchPipelineStage::PLAN));
            }
        }
        (new QueuedWatchBatchRunner($context, $executor))->advance($run);
        self::assertSame(WatchRunStatus::FAILED, $run->getStatus());
        self::assertSame('queued_stage_retry_exhausted', $run->getErrors()[0]['code']);
        self::assertSame(10.0, $run->getProviderCreditsCommitted());
        self::assertSame(0.0, $run->getProviderCreditsReserved());
    }

    public function testEmptyProviderAccountFailsAtOnceAndBillsOnlyWhatWasSpent(): void
    {
        [$run, $context] = $this->fixture();
        $executor = $this->createMock(WatchPipelineStageExecutorInterface::class);
        $executor->expects(self::once())->method('execute')->willReturnCallback(function () use ($run): never {
            // The collect stage gave back the reservations of the refused pages.
            $run->recordProviderAttempt(4.0);
            $run->recordProviderAttempt(4.0, 0.0);
            throw new \Watch\Infrastructure\Providers\WatchProviderAccountEmptyException('empty');
        });
        (new QueuedWatchBatchRunner($context, $executor))->advance($run);
        self::assertSame(WatchRunStatus::FAILED, $run->getStatus());
        self::assertSame('provider_account_empty', $run->getErrors()[0]['code']);
        self::assertSame('provider_account_empty', $run->getWatch()->getLastErrorCode());
        self::assertSame(0.0, $run->getProviderCreditsCommitted());
        self::assertSame(0.0, $run->getProviderCreditsReserved());
        // A later pass does nothing more.
        (new QueuedWatchBatchRunner($context, $executor))->advance($run);
    }

    public function testSavedArtifactWinsEvenIfProcessStoppedBeforeReturning(): void
    {
        [$run, $context] = $this->fixture();
        $state = new WatchStageState((string) $run->getWatch()->getId(), (string) $run->getId(), $run->getIdempotencyKey());
        for ($i = 0; $i < 3; ++$i) { $run->beginQueuedStage(WatchPipelineStage::PLAN); }
        $context->complete($state, WatchPipelineStage::PLAN);
        $executor = $this->createMock(WatchPipelineStageExecutorInterface::class);
        $executor->expects(self::once())->method('execute')->with(WatchPipelineStage::DISCOVER, self::callback(static fn(WatchStageState $s): bool => $s->hasCompleted(WatchPipelineStage::PLAN)))->willReturn($state);
        (new QueuedWatchBatchRunner($context, $executor))->advance($run);
        self::assertNull($run->getCompletedAt());
    }

    public function testCancelledRunNeverExecutesAnotherStage(): void
    {
        [$run, $context] = $this->fixture();
        $run->complete(WatchRunStatus::CANCELLED);
        $executor = $this->createMock(WatchPipelineStageExecutorInterface::class);
        $executor->expects(self::never())->method('execute');
        (new QueuedWatchBatchRunner($context, $executor))->advance($run);
    }

    public function testConcurrentProcessorCannotEnterLockedRun(): void
    {
        [$run, $context] = $this->fixture();
        $executor = $this->createMock(WatchPipelineStageExecutorInterface::class);
        $executor->expects(self::never())->method('execute');
        $repository = $this->createMock(\Doctrine\ORM\EntityRepository::class);
        $repository->method('findBy')->willReturn([$run]);
        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $em->expects(self::never())->method('refresh');
        $processor = new \Watch\Infrastructure\Temporal\QueuedWatchProcessor($em, new QueuedWatchBatchRunner($context, $executor), new \Watch\Application\Services\WatchFeatureGate(false), new \Psr\Log\NullLogger());
        $directory = dirname(__DIR__, 4) . '/var/watch-workflows';
        if (!is_dir($directory)) { mkdir($directory, 0770, true); }
        $path = $directory . '/queued-' . $run->getId() . '.lock';
        $lock = fopen($path, 'c');
        try {
            self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            $processor->process();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            unlink($path);
        }
    }

    private function fixture(): array
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Queue test', $user);
        $watch = new WatchEntity($workspace, $folder, $user, 'Queue test', WatchMode::URL);
        $run = new WatchRunEntity($watch, 'queue-test');
        $run->reserveQuota(10, new \DateTimeImmutable('first day of this month'), new \DateTimeImmutable('+3 hours'))->beginLaunch();
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $watches->method('find')->willReturn($watch);
        $runs = $this->createMock(WatchRunRepositoryInterface::class);
        $runs->method('find')->willReturn($run);
        $payloads = [];
        $storage = $this->createMock(EvidenceStorageInterface::class);
        // Capture by reference so writes are visible to subsequent cron passes.
        $storage->method('exists')->willReturnCallback(function (string $key) use (&$payloads): bool { return isset($payloads[$key]); });
        $storage->method('put')->willReturnCallback(function (string $key, string $value) use (&$payloads): void { $payloads[$key] = $value; });
        $storage->method('read')->willReturnCallback(function (string $key) use (&$payloads): string { return $payloads[$key]; });
        return [$run, new WatchStageContext($watches, $runs, new WatchPipelineArtifactStore($storage))];
    }
}
