<?php
declare(strict_types=1);
namespace Tests\Unit\Cron;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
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
            $process = new Process([PHP_BINARY, $dir . '/cron.php']);
            $process->setTimeout(5);
            $process->run();
            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            self::assertSame('', $process->getOutput());
            self::assertSame('', $process->getErrorOutput());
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