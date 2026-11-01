<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Temporal;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Temporal\Activity\ActivityOptionsInterface;
use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;
use Temporal\Workflow\WorkflowInterface;
use Temporal\Workflow\WorkflowMethod;
use Watch\Infrastructure\Temporal\TemporalWorkflowRuntime;
use Watch\Infrastructure\Temporal\Execute\DeterministicWatchStageExecutor;
use Watch\Infrastructure\Temporal\Execute\ExecuteWatchActivity;
use Watch\Infrastructure\Temporal\Execute\ExecuteWatchActivityInterface;
use Watch\Infrastructure\Temporal\Execute\ExecuteWatchInput;
use Watch\Infrastructure\Temporal\Execute\ExecuteWatchWorkflow;
use Watch\Infrastructure\Temporal\Execute\ExecuteWatchWorkflowInterface;
use Watch\Infrastructure\Temporal\Execute\LocalWatchWorkflowRunner;
use Watch\Infrastructure\Temporal\Execute\WatchPipelineStage;
use Watch\Infrastructure\Temporal\Execute\WatchPipelineStageExecutorInterface;
use Watch\Infrastructure\Temporal\Execute\WatchStageState;

final class ExecuteWatchWorkflowContractTest extends TestCase
{
    public function testVersionedWorkflowAndActivitiesAreDeclared(): void
    {
        $workflow = new ReflectionClass(ExecuteWatchWorkflowInterface::class);
        $activities = new ReflectionClass(ExecuteWatchActivityInterface::class);
        self::assertCount(1, $workflow->getAttributes(WorkflowInterface::class));
        self::assertCount(1, $activities->getAttributes(ActivityInterface::class));

        $method = new ReflectionMethod(ExecuteWatchWorkflowInterface::class, 'run');
        self::assertSame(
            'Avatawork.Watch.ExecuteV1',
            $method->getAttributes(WorkflowMethod::class)[0]->newInstance()->name,
        );
        $method = new ReflectionMethod(
            ExecuteWatchActivityInterface::class,
            'execute',
        );
        self::assertSame(
            'Avatawork.Watch.ExecuteV1.Stage',
            $method->getAttributes(ActivityMethod::class)[0]
                ->newInstance()
                ->name,
        );
    }

    public function testLocalRunnerExecutesEveryStageWithoutHttpRequest(): void
    {
        $executor = new DeterministicWatchStageExecutor();
        $result = (new LocalWatchWorkflowRunner($executor))->run($this->input());

        self::assertSame('succeeded', $result->status);
        self::assertSame(WatchPipelineStage::ORDER, $result->completedStages);
        self::assertSame(WatchPipelineStage::ORDER, $executor->calls());
        self::assertSame(10, $result->usage['requests']);
    }

    public function testWorkflowCreatesItsActivityStubThroughTheRuntime(): void
    {
        $activity = new ExecuteWatchActivity(
            new DeterministicWatchStageExecutor(),
        );
        $factoryCalls = 0;
        $runtime = new TemporalWorkflowRuntime(
            static function (
                string $activityInterface,
                ActivityOptionsInterface $options,
            ) use ($activity, &$factoryCalls): object {
                self::assertSame(
                    ExecuteWatchActivityInterface::class,
                    $activityInterface,
                );
                self::assertNotNull($options);
                ++$factoryCalls;

                return $activity;
            },
        );

        new ExecuteWatchWorkflow(runtime: $runtime);

        self::assertSame(1, $factoryCalls);
    }

    public function testResumeSkipsAlreadyCompletedStages(): void
    {
        $firstExecutor = new DeterministicWatchStageExecutor();
        $activity = new ExecuteWatchActivity($firstExecutor);
        $state = new WatchStageState('watch-1', 'run-1', 'idem-1');
        $state = $activity->execute(WatchPipelineStage::PLAN, $state);
        $state = $activity->execute(WatchPipelineStage::DISCOVER, $state);

        $resumedExecutor = new DeterministicWatchStageExecutor();
        $result = (new LocalWatchWorkflowRunner($resumedExecutor))->run($this->input(), $state);

        self::assertSame('succeeded', $result->status);
        self::assertSame(array_slice(WatchPipelineStage::ORDER, 2), $resumedExecutor->calls());
        self::assertCount(10, $result->completedStages);
    }

    public function testRecoverableStageErrorsProducePartialResult(): void
    {
        $executor = new class implements WatchPipelineStageExecutorInterface {
            public function execute(string $stage, WatchStageState $state): WatchStageState
            {
                $errors = $stage === WatchPipelineStage::COLLECT
                    ? [['stage' => $stage, 'code' => 'one_source_failed', 'retryable' => true]]
                    : [];
                return $state->complete($stage, errors: $errors);
            }
        };
        $result = (new LocalWatchWorkflowRunner($executor))->run($this->input());
        self::assertSame('partial', $result->status);
        self::assertSame('one_source_failed', $result->errors[0]['code']);
        self::assertContains(WatchPipelineStage::DELIVER, $result->completedStages);
    }

    public function testStageActivityIsIdempotent(): void
    {
        $executor = new DeterministicWatchStageExecutor();
        $activity = new ExecuteWatchActivity($executor);
        $state = $activity->execute(
            WatchPipelineStage::PLAN,
            new WatchStageState('watch-1', 'run-1', 'idem-1'),
        );
        $same = $activity->execute(WatchPipelineStage::PLAN, $state);
        self::assertSame($state, $same);
        self::assertSame([WatchPipelineStage::PLAN], $executor->calls());
    }

    public function testTerminalStageFailureProducesRecoverableFailedResult(): void
    {
        $executor = new DeterministicWatchStageExecutor(WatchPipelineStage::COLLECT);
        $result = (new LocalWatchWorkflowRunner($executor))->run($this->input());

        self::assertSame('failed', $result->status);
        self::assertContains(WatchPipelineStage::FAIL, $result->completedStages);
        self::assertSame('workflow_failed', $result->errors[0]['code']);
        self::assertSame(
            [
                WatchPipelineStage::PLAN,
                WatchPipelineStage::DISCOVER,
                WatchPipelineStage::COLLECT,
                WatchPipelineStage::FAIL,
            ],
            $executor->calls(),
        );
    }

    private function input(): ExecuteWatchInput
    {
        return new ExecuteWatchInput('watch-1', 'run-1', 'idem-1', '2026-07-22T00:00:00+00:00');
    }
}
