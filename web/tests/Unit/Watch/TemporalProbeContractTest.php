<?php

declare(strict_types=1);

namespace Tests\Unit\Watch;

use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;
use ReflectionClass;
use ReflectionMethod;
use Temporal\Activity\ActivityOptionsInterface;
use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;
use Temporal\Workflow\WorkflowInterface;
use Temporal\Workflow\WorkflowMethod;
use Watch\Infrastructure\Temporal\TemporalWorkflowRuntime;
use Watch\Infrastructure\Temporal\Probe\TemporalProbeActivity;
use Watch\Infrastructure\Temporal\Probe\TemporalProbeActivityInterface;
use Watch\Infrastructure\Temporal\Probe\TemporalProbeInput;
use Watch\Infrastructure\Temporal\Probe\TemporalProbeResult;
use Watch\Infrastructure\Temporal\Probe\TemporalProbeWorkflow;
use Watch\Infrastructure\Temporal\Probe\TemporalProbeWorkflowInterface;
use Watch\Infrastructure\Temporal\WatchTemporalWorker;
use Watch\Infrastructure\Temporal\Execute\ExecuteWatchActivity;
use Watch\Infrastructure\Temporal\Execute\ExecuteWatchWorkflow;

final class TemporalProbeContractTest extends TestCase
{
    public function testProbeContractsAreDeclaredForTemporal(): void
    {
        $workflow = new ReflectionClass(TemporalProbeWorkflowInterface::class);
        $activity = new ReflectionClass(TemporalProbeActivityInterface::class);

        self::assertCount(1, $workflow->getAttributes(WorkflowInterface::class));
        self::assertCount(1, $activity->getAttributes(ActivityInterface::class));

        $workflowMethod = new ReflectionMethod(TemporalProbeWorkflowInterface::class, 'run');
        $activityMethod = new ReflectionMethod(TemporalProbeActivityInterface::class, 'ping');

        $workflowAttribute = $workflowMethod->getAttributes(WorkflowMethod::class)[0]->newInstance();
        $activityAttribute = $activityMethod->getAttributes(ActivityMethod::class)[0]->newInstance();

        self::assertSame('Avatawork.Watch.TemporalProbe', $workflowAttribute->name);
        self::assertSame('Avatawork.Watch.Probe.Ping', $activityAttribute->name);
    }

    public function testProbeActivityCanBeCheckedWithoutExternalService(): void
    {
        $result = (new TemporalProbeActivity())->ping(new TemporalProbeInput('local-contract', 0));

        self::assertTrue($result->successful);
        self::assertSame('local-contract', $result->nonce);
        self::assertSame(1, $result->attempt);
    }

    public function testProbeUsesRuntimeForItsActivityStubAndTimer(): void
    {
        $result = new TemporalProbeResult(
            'runtime-contract',
            1,
            '2026-07-30T00:00:00+00:00',
        );
        $activity = new class ($result) {
            public function __construct(
                private readonly TemporalProbeResult $result,
            ) {
            }

            public function ping(TemporalProbeInput $input): TemporalProbeResult
            {
                TestCase::assertSame($this->result->nonce, $input->nonce);

                return $this->result;
            }
        };
        $timer = $this->createMock(PromiseInterface::class);
        $timerSeconds = null;
        $runtime = new TemporalWorkflowRuntime(
            static function (
                string $activityInterface,
                ActivityOptionsInterface $options,
            ) use ($activity): object {
                self::assertSame(
                    TemporalProbeActivityInterface::class,
                    $activityInterface,
                );
                self::assertNotNull($options);

                return $activity;
            },
            static function (int $seconds) use (
                $timer,
                &$timerSeconds,
            ): PromiseInterface {
                $timerSeconds = $seconds;

                return $timer;
            },
        );
        $workflow = new TemporalProbeWorkflow($runtime);
        $generator = $workflow->run(
            new TemporalProbeInput('runtime-contract', 2),
        );

        self::assertSame($timer, $generator->current());
        self::assertSame($result, $generator->send(null));
        $generator->send($result);

        self::assertSame(2, $timerSeconds);
        self::assertSame($result, $generator->getReturn());
    }

    public function testWorkerRegistersProbeAndVersionedTaskQueue(): void
    {
        $worker = new WatchTemporalWorker();

        self::assertSame('avatawork-watch-v1', WatchTemporalWorker::DEFAULT_TASK_QUEUE);
        self::assertSame([TemporalProbeWorkflow::class, ExecuteWatchWorkflow::class], $worker->workflowTypes());
        self::assertInstanceOf(TemporalProbeActivity::class, $worker->activityImplementations()[0]);
        self::assertInstanceOf(ExecuteWatchActivity::class, $worker->activityImplementations()[1]);
    }

    /** @dataProvider invalidInputProvider */
    public function testProbeInputRejectsUnsafeBounds(string $nonce, int $timer, int $failures): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new TemporalProbeInput($nonce, $timer, $failures);
    }

    /** @return iterable<string,array{string,int,int}> */
    public function invalidInputProvider(): iterable
    {
        yield 'empty nonce' => ['', 0, 0];
        yield 'long timer' => ['nonce', 31, 0];
        yield 'too many failures' => ['nonce', 0, 3];
    }
}
