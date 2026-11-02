<?php

declare(strict_types=1);

namespace Tests\Unit\Cron;

use Cron\Domain\Events\CronEvent;
use Cron\Infrastructure\CronRunner;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\ListenerProviderInterface;
use RuntimeException;

/** Audit Infosoluces C2-36 : une tâche en échec arrêtait toutes les suivantes. */
final class CronRunnerTest extends TestCase
{
    public function testATaskThatFailsDoesNotStopTheNextOnes(): void
    {
        $ran = [];
        $listeners = [
            function () use (&$ran): void { $ran[] = 'first'; },
            function (): void { throw new RuntimeException('database down'); },
            function () use (&$ran): void { $ran[] = 'releases reserved credits'; },
        ];
        $provider = new class ($listeners) implements ListenerProviderInterface {
            public function __construct(private array $listeners) {}
            public function getListenersForEvent(object $event): iterable { return $this->listeners; }
        };

        $failed = (new CronRunner($provider))->run(new CronEvent());

        self::assertSame(['first', 'releases reserved credits'], $ran);
        self::assertSame(['Closure'], $failed);
    }

    /** Relecture du 15/10 : une erreur SQL fermait la connexion et toutes les tâches suivantes échouaient. */
    public function testAfterAClosedConnectionTheRemainingTasksWaitForTheNextRun(): void
    {
        $open = true;
        $ran = [];
        $em = $this->createStub(\Doctrine\ORM\EntityManagerInterface::class);
        $em->method('isOpen')->willReturnCallback(function () use (&$open): bool { return $open; });
        $listeners = [
            function () use (&$open): void { $open = false; throw new RuntimeException('SQL error'); },
            function () use (&$ran): void { $ran[] = 'second'; },
            function () use (&$ran): void { $ran[] = 'third'; },
        ];
        $provider = new class ($listeners) implements ListenerProviderInterface {
            public function __construct(private array $listeners) {}
            public function getListenersForEvent(object $event): iterable { return $this->listeners; }
        };

        $failed = (new CronRunner($provider, null, $em))->run(new CronEvent());

        self::assertSame([], $ran);
        self::assertCount(3, $failed);
    }

    public function testAFailedTaskLeavesNoHalfDoneChangesForTheNextOne(): void
    {
        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em->method('isOpen')->willReturn(true);
        $em->expects(self::once())->method('clear');
        $listeners = [
            function (): void { throw new RuntimeException('half done'); },
            function (): void {},
        ];
        $provider = new class ($listeners) implements ListenerProviderInterface {
            public function __construct(private array $listeners) {}
            public function getListenersForEvent(object $event): iterable { return $this->listeners; }
        };

        (new CronRunner($provider, null, $em))->run(new CronEvent());
    }
}
