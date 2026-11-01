<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Temporal;

use PHPUnit\Framework\TestCase;
use Watch\Infrastructure\Temporal\LocalWatchWorkflowLauncher;
use Watch\Infrastructure\Temporal\Execute\LocalWatchWorkflowRunner;
use Watch\Infrastructure\Temporal\Execute\DeterministicWatchStageExecutor;

final class LocalWatchWorkflowLauncherTest extends TestCase
{
    public function testAnotherProcessLockIsVisibleAndItsReleaseIsDetected(): void
    {
        $id = 'test-' . bin2hex(random_bytes(16));
        $path = dirname(__DIR__, 4) . '/var/watch-workflows/' . hash('sha256', $id) . '.lock';
        if (!is_dir(dirname($path))) { mkdir(dirname($path), 0770, true); }
        $launcher = new LocalWatchWorkflowLauncher(new LocalWatchWorkflowRunner(new DeterministicWatchStageExecutor()));
        self::assertFalse($launcher->hasStarted($id));
        $handle = fopen($path, 'c+');
        try {
            flock($handle, LOCK_EX);
            self::assertTrue($launcher->hasStarted($id));
            self::assertTrue($launcher->isRunning($id));
            flock($handle, LOCK_UN);
            self::assertFalse($launcher->isRunning($id));
            self::assertTrue($launcher->hasStarted($id));
        } finally {
            fclose($handle);
            unlink($path);
        }
    }
}
