<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Migration;

use Doctrine\DBAL\DriverManager;
use Migrations\Sqlite\Version44810;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class WatchQuotaMigrationTest extends TestCase
{
    public function testExistingUsageIsBackfilledAndLeaseColumnsAreAdded(): void
    {
        require_once dirname(__DIR__, 4) . '/migrations/sqlite/Version44810.php';
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement(
            'CREATE TABLE watch_run ('
            . 'id BLOB NOT NULL PRIMARY KEY, watch_id BLOB NOT NULL, usage CLOB NOT NULL, '
            . 'created_at DATETIME NOT NULL, completed_at DATETIME DEFAULT NULL)'
        );
        $connection->executeStatement(
            'CREATE TABLE web_ingestion_job (id BLOB NOT NULL PRIMARY KEY, status VARCHAR(32) NOT NULL)'
        );
        $connection->executeStatement(
            'CREATE TABLE credit_reservation (id BLOB NOT NULL PRIMARY KEY)'
        );
        $connection->insert('credit_reservation', ['id' => 'reservation-one']);
        $connection->insert('watch_run', [
            'id' => 'run-one',
            'watch_id' => 'watch-one',
            'usage' => json_encode(['provider_credits' => 7], JSON_THROW_ON_ERROR),
            'created_at' => '2026-07-29 10:00:00',
            'completed_at' => '2026-07-29 10:05:00',
        ]);

        $migration = new Version44810($connection, new NullLogger());
        $migration->up($connection->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement(
                $query->getStatement(),
                $query->getParameters(),
                $query->getTypes(),
            );
        }

        $run = $connection->fetchAssociative(
            'SELECT quota_period_start, provider_credits_reserved, '
            . 'provider_credits_committed, quota_status FROM watch_run WHERE id = ?',
            ['run-one'],
        );
        self::assertSame('2026-07-01 00:00:00', $run['quota_period_start']);
        self::assertSame(0.0, (float) $run['provider_credits_reserved']);
        self::assertSame(7.0, (float) $run['provider_credits_committed']);
        self::assertSame('settled', $run['quota_status']);

        $jobColumns = array_column(
            $connection->fetchAllAssociative('PRAGMA table_info(web_ingestion_job)'),
            'name',
        );
        self::assertContains('credit_reservation_id', $jobColumns);
        self::assertContains('sync_lease_token', $jobColumns);
        self::assertContains('sync_lease_expires_at', $jobColumns);

        $reservationColumns = array_column(
            $connection->fetchAllAssociative('PRAGMA table_info(credit_reservation)'),
            'name',
        );
        self::assertContains('expiry_policy', $reservationColumns);
        self::assertContains('request_fingerprint', $reservationColumns);
        self::assertSame(
            str_repeat('0', 64),
            $connection->fetchOne(
                'SELECT request_fingerprint FROM credit_reservation'
            ),
        );
    }
}
