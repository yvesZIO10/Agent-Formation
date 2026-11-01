<?php

declare(strict_types=1);

namespace Cron\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;

/**
 * Lets one application instance at a time run the scheduled tasks (US-090).
 *
 * Every container starts its own cron loop. With several instances behind a
 * load balancer, each of them asks for the run every minute; the database
 * grants it to one. The lock belongs to the database session: an instance
 * that dies releases it, and another instance takes over at its next tick.
 *
 * SQLite serves a single machine and has no such lock: the run is granted.
 */
final class CronRunGuard
{
    public const LOCK = 'avatawork-cron';

    /**
     * Seconds that must separate two runs. The loops of two instances are
     * not aligned: without it, the tasks would run once per instance and
     * per minute, one after the other.
     */
    public const MIN_INTERVAL = 45;

    private bool $held = false;

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function acquire(int $now): bool
    {
        if (!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return true;
        }

        $granted = $this->connection->fetchOne('SELECT GET_LOCK(?, 0)', [self::LOCK]);
        if ((int) $granted !== 1) {
            return false;
        }
        $this->held = true;

        if ($now - $this->lastRun() < self::MIN_INTERVAL) {
            $this->release();

            return false;
        }

        return true;
    }

    public function release(): void
    {
        if (!$this->held) {
            return;
        }

        $this->connection->fetchOne('SELECT RELEASE_LOCK(?)', [self::LOCK]);
        $this->held = false;
    }

    /** Time of the last completed run, written by the SaveLastRun listener. */
    private function lastRun(): int
    {
        $value = $this->connection->fetchOne('SELECT value FROM `option` WHERE `key` = ?', ['cron']);
        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) ? (int) ($decoded['last_run'] ?? 0) : 0;
    }
}
