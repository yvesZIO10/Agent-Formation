<?php

declare(strict_types=1);

use Cron\Domain\Events\CronEvent;
use Cron\Infrastructure\CronRunGuard;
use Cron\Infrastructure\CronRunner;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Shared\Infrastructure\Tenancy\WorkspaceScope;

// A manual CLI run and the OS scheduler must not overlap on this host.
$cronLockDirectory = __DIR__ . '/var/lock';
if (!is_dir($cronLockDirectory) && !mkdir($cronLockDirectory, 0700, true) && !is_dir($cronLockDirectory)) {
    throw new RuntimeException('Cron lock directory is unavailable.');
}
$cronLock = fopen($cronLockDirectory . '/central-cron.lock', 'c');
if ($cronLock === false) { throw new RuntimeException('Cron lock is unavailable.'); }
if (!flock($cronLock, LOCK_EX | LOCK_NB)) {
    fclose($cronLock);
    exit(0);
}
// The OS releases this lock even when a process is interrupted.
register_shutdown_function(static function () use ($cronLock): void {
    flock($cronLock, LOCK_UN);
    fclose($cronLock);
});
// Application start timestamp
define('APP_START', microtime(true));

/** @var ContainerInterface $container */
$container = include __DIR__ . '/bootstrap/app.php';

// One instance at a time runs the scheduled tasks (US-090): with several
// application containers, the others leave this tick to the one that holds
// the lock of the database. The file lock above only covers this host.
$guard = null;
try {
    /** @var EntityManagerInterface $em */
    $em = $container->get(EntityManagerInterface::class);
    $guard = new CronRunGuard($em->getConnection());
} catch (NotFoundExceptionInterface) {
    // No database yet: nothing to coordinate.
}

if ($guard !== null && !$guard->acquire(time())) {
    exit(0);
}

$failed = [];
try {
    // Renewals and purges work across the workspaces.
    try {
        $container->get(WorkspaceScope::class)->disable();
    } catch (NotFoundExceptionInterface) {
        // No database yet: nothing to filter.
    }

    // Each task runs in its own try/catch (C2-36): a failing task is logged
    // as an alert and does not stop the tasks after it.
    /** @var CronRunner $runner */
    $runner = $container->get(CronRunner::class);
    $failed = $runner->run(new CronEvent());

    try {
        // Persist data
        /** @var EntityManagerInterface $em */
        $em = $container->get(EntityManagerInterface::class);
        // Closed by a failing task: nothing is safe to write any more.
        if ($em->isOpen()) {
            $em->flush();
        }
    } catch (NotFoundExceptionInterface) {
        // Do nothing
    }
} finally {
    $guard?->release();
}

file_put_contents(__DIR__ . '/var/lock/central-cron-completed.json', json_encode([
    'completed_at' => gmdate(DATE_ATOM),
    'duration_seconds' => round(microtime(true) - APP_START, 3),
], JSON_THROW_ON_ERROR));

exit($failed === [] ? 0 : 1);
