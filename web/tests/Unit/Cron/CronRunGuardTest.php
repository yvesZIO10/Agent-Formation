<?php

declare(strict_types=1);

namespace Tests\Unit\Cron;

use Cron\Infrastructure\CronRunGuard;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

/**
 * US-090: SQLite serves a single machine, the scheduled tasks always run.
 * The behaviour with several instances is proven on MySQL.
 */
final class CronRunGuardTest extends TestCase
{
    public function testSingleMachineAlwaysRuns(): void
    {
        $guard = new CronRunGuard(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));

        self::assertTrue($guard->acquire(1_800_000_000));
        self::assertTrue($guard->acquire(1_800_000_001));
        $guard->release();
    }

    public function testCronEntryPointAsksBeforeRunning(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/cron.php');

        self::assertStringContainsString('new CronRunGuard(', $source);
        self::assertLessThan(
            strpos($source, 'new CronEvent()'),
            strpos($source, '->acquire('),
            'The run must be granted before the tasks are dispatched.',
        );
        self::assertStringContainsString('$guard?->release();', $source);
    }
}
