<?php
declare(strict_types=1);
namespace Tests\Unit\Cron;
use PHPUnit\Framework\TestCase;
final class CronEntryPointLockTest extends TestCase
{
    public function testConcurrentInvocationExitsBeforeBootstrappingApplication(): void
    {
        $dir = sys_get_temp_dir() . '/avatawork-cron-lock-' . bin2hex(random_bytes(8));
        mkdir($dir . '/var/lock', 0700, true);
        copy(dirname(__DIR__, 3) . '/cron.php', $dir . '/cron.php');
        $handle = fopen($dir . '/var/lock/central-cron.lock', 'c');
        self::assertIsResource($handle);
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));
        try {
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/cron.php') . ' 2>&1', $output, $status);
            self::assertSame(0, $status, implode("
", $output));
            self::assertSame([], $output);
            self::assertFileDoesNotExist($dir . '/var/lock/central-cron-completed.json');
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
            unlink($dir . '/var/lock/central-cron.lock');
            unlink($dir . '/cron.php');
            rmdir($dir . '/var/lock'); rmdir($dir . '/var'); rmdir($dir);
        }
    }
}