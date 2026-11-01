<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Microsoft\Infrastructure\Temporal\SharePointImportActivityInterface;
use Microsoft\Infrastructure\Temporal\SharePointImportWorkflowInterface;
use Microsoft\Infrastructure\Temporal\SharePointImportWorkflowLauncher;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;
use Temporal\Workflow\WorkflowInterface;
use Temporal\Workflow\WorkflowMethod;

final class TemporalSharePointImportContractTest extends TestCase
{
    public function testWorkflowAcceptsDynamicActivityProxyAndReturnsTerminalResult(): void
    {
        $input = new \Microsoft\Infrastructure\Temporal\SharePointImportWorkflowInput('11111111-1111-4111-8111-111111111111');
        $result = new \Microsoft\Infrastructure\Temporal\SharePointImportWorkflowResult('succeeded');
        $proxy = new class {
            public array $calls = [];
            public function __call(string $name, array $arguments): string {
                $this->calls[] = [$name, $arguments];
                return 'activity-promise';
            }
        };
        $runtime = new \Watch\Infrastructure\Temporal\TemporalWorkflowRuntime(
            static fn() => $proxy,
        );
        $workflow = new \Microsoft\Infrastructure\Temporal\SharePointImportWorkflow(runtime: $runtime);
        $run = $workflow->run($input);
        self::assertSame('activity-promise', $run->current());
        self::assertSame([['process', [$input]]], $proxy->calls);
        $run->send($result);
        self::assertFalse($run->valid());
        self::assertSame($result, $run->getReturn());
    }
    public function testSharePointImportUsesAnOpaqueVersionedTemporalContract(): void
    {
        $workflow = new ReflectionClass(SharePointImportWorkflowInterface::class);
        $activity = new ReflectionClass(SharePointImportActivityInterface::class);

        self::assertCount(1, $workflow->getAttributes(WorkflowInterface::class));
        self::assertCount(1, $activity->getAttributes(ActivityInterface::class));

        $workflowMethod = new ReflectionMethod(SharePointImportWorkflowInterface::class, 'run');
        $activityMethod = new ReflectionMethod(SharePointImportActivityInterface::class, 'process');

        self::assertSame(
            'Avatawork.SharePoint.ImportV1',
            $workflowMethod->getAttributes(WorkflowMethod::class)[0]->newInstance()->name,
        );
        self::assertNull($activityMethod->getAttributes(ActivityMethod::class)[0]->newInstance()->name);
        self::assertSame('avatawork-sharepoint-v1', SharePointImportWorkflowLauncher::TASK_QUEUE);
    }
}
