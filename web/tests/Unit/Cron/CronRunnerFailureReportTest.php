<?php

declare(strict_types=1);

namespace Tests\Unit\Cron;

use Cron\Domain\Events\CronEvent;
use Cron\Infrastructure\CronRunner;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\ListenerProviderInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * C2-36: a scheduled task that fails does not stop the tasks after it.
 * Before this correction cron.php dispatched the event through the shared
 * dispatcher, which has no try/catch: the first exception ended the tick.
 */
final class CronRunnerFailureReportTest extends TestCase
{
    public function testAFailingTaskIsReportedAndTheNextTasksStillRun(): void
    {
        $ran = [];
        $first = new class ($ran) {
            public function __construct(private array &$ran)
            {
            }

            public function __invoke(CronEvent $event): void
            {
                $this->ran[] = 'first';
            }
        };
        $broken = new class {
            public function __invoke(CronEvent $event): void
            {
                throw new RuntimeException('renewal exploded');
            }
        };
        $last = static function (CronEvent $event) use (&$ran): void {
            $ran[] = 'last';
        };
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('critical')->with(
            self::anything(),
            self::callback(static fn (array $context): bool => ($context['event'] ?? null) === 'cron_listener_failed'
                && $context['listener'] === $broken::class
                && $context['exception'] instanceof RuntimeException),
        );

        $failed = (new CronRunner($this->provider([$first, $broken, $last]), $logger))->run(new CronEvent());

        self::assertSame(['first', 'last'], $ran, 'the task after the failing one did not run');
        self::assertSame([$broken::class], $failed);
    }

    public function testWhenEveryTaskRunsNothingIsReported(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('critical');
        $count = 0;
        $task = static function (CronEvent $event) use (&$count): void {
            $count++;
        };

        $failed = (new CronRunner($this->provider([$task, $task]), $logger))->run(new CronEvent());

        self::assertSame([], $failed);
        self::assertSame(2, $count);
    }

    public function testWithoutALoggerTheFailureIsStillReturned(): void
    {
        $broken = static function (CronEvent $event): void {
            throw new RuntimeException('no logger here');
        };

        $failed = (new CronRunner($this->provider([$broken])))->run(new CronEvent());

        self::assertCount(1, $failed);
    }

    public function testTheCronEntryPointRunsTheTasksThroughTheRunner(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/cron.php');

        self::assertStringContainsString('CronRunner::class', $source);
        self::assertStringContainsString('->run(new CronEvent())', $source);
        self::assertStringNotContainsString('->dispatch(new CronEvent())', $source);
        self::assertStringContainsString("exit(\$failed === [] ? 0 : 1);", $source);
    }

    /** @param list<callable> $listeners */
    private function provider(array $listeners): ListenerProviderInterface
    {
        return new class ($listeners) implements ListenerProviderInterface {
            public function __construct(private array $listeners)
            {
            }

            public function getListenersForEvent(object $event): iterable
            {
                yield from $this->listeners;
            }
        };
    }
}
