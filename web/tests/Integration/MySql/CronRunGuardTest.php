<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Cron\Infrastructure\CronRunGuard;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ramsey\Uuid\Uuid;

/**
 * US-090: with several application instances, the scheduled tasks run on
 * one of them at a time, and once per minute for all of them together.
 */
final class CronRunGuardTest extends MySqlTestCase
{
    private const NOW = 1_800_000_000;

    /** @var list<Connection> */
    private array $instances = [];

    protected function tearDown(): void
    {
        $this->connection()->fetchOne('SELECT RELEASE_LOCK(?)', [CronRunGuard::LOCK]);
        foreach ($this->instances as $connection) {
            $connection->close();
        }
        $this->instances = [];

        parent::tearDown();
    }

    public function testOnlyOneInstanceRunsAtATime(): void
    {
        $first = new CronRunGuard($this->connection());
        $second = new CronRunGuard($this->otherInstance());

        self::assertTrue($first->acquire(self::NOW));
        self::assertFalse($second->acquire(self::NOW));

        $first->release();

        self::assertTrue($second->acquire(self::NOW));
        $second->release();
    }

    public function testRunIsRefusedWhenAnotherInstanceJustRan(): void
    {
        $this->lastRunWas(self::NOW - 10);
        $guard = new CronRunGuard($this->connection());

        self::assertFalse($guard->acquire(self::NOW));
        // The refusal keeps nothing: the next tick can ask again.
        self::assertSame(1, (int) $this->otherInstance()->fetchOne('SELECT IS_FREE_LOCK(?)', [CronRunGuard::LOCK]));
    }

    public function testRunIsGrantedOnceTheIntervalHasPassed(): void
    {
        $this->lastRunWas(self::NOW - CronRunGuard::MIN_INTERVAL);
        $guard = new CronRunGuard($this->connection());

        self::assertTrue($guard->acquire(self::NOW));
        $guard->release();
    }

    public function testInstanceThatDiesFreesTheRun(): void
    {
        $dying = $this->otherInstance();
        self::assertTrue((new CronRunGuard($dying))->acquire(self::NOW));
        self::assertFalse((new CronRunGuard($this->connection()))->acquire(self::NOW));

        // The container is killed: its database session ends without release.
        $dying->close();
        $this->waitUntilTheLockIsFreed();

        self::assertTrue((new CronRunGuard($this->connection()))->acquire(self::NOW));
    }

    /**
     * The server frees the lock when it processes the end of the session, a
     * moment after the client closed it. The next instance asks a minute
     * later; the test asks at once, so it waits for the server, 5 s at most.
     */
    private function waitUntilTheLockIsFreed(): void
    {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            if ((int) $this->connection()->fetchOne('SELECT IS_FREE_LOCK(?)', [CronRunGuard::LOCK]) === 1) {
                return;
            }
            usleep(100_000);
        }
    }

    public function testReleaseWithoutRunIsHarmless(): void
    {
        $guard = new CronRunGuard($this->connection());
        $guard->release();

        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT IS_FREE_LOCK(?)', [CronRunGuard::LOCK]));
    }

    private function lastRunWas(int $timestamp): void
    {
        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM `option` WHERE `key` = ?', ['cron']);
        $connection->insert('`option`', [
            'id' => Uuid::uuid7()->getBytes(),
            'created_at' => '2026-09-30 00:00:00',
            '`key`' => 'cron',
            'value' => json_encode(['last_run' => $timestamp]),
        ]);
    }

    /** A second database session, as a second application container has. */
    private function otherInstance(): Connection
    {
        $connection = DriverManager::getConnection($this->connection()->getParams());
        $this->instances[] = $connection;

        return $connection;
    }
}
