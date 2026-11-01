<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Security\PersistentRateLimiter;

final class PersistentRateLimiterTest extends TestCase
{
    public function testLimitUsesAtomicCountersAndStoresNoRawIdentifier(): void
    {
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $connection->executeStatement(
            'CREATE TABLE security_rate_limit ('
            . 'key_hash VARCHAR(64) PRIMARY KEY, '
            . 'attempts INTEGER NOT NULL, '
            . 'window_expires_at BIGINT NOT NULL)'
        );

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $limiter = new PersistentRateLimiter($entityManager, 'test-hmac-key');
        $now = new DateTimeImmutable('@1700000000');

        self::assertTrue(
            $limiter->consume('recovery', 'person@example.test', 2, 60, $now)->allowed
        );
        self::assertTrue(
            $limiter->consume('recovery', 'person@example.test', 2, 60, $now)->allowed
        );
        $blocked = $limiter->consume(
            'recovery',
            'person@example.test',
            2,
            60,
            $now
        );

        self::assertFalse($blocked->allowed);
        self::assertSame(3, $blocked->attempts);
        self::assertGreaterThan(0, $blocked->retryAfter);

        $row = $connection->fetchAssociative(
            'SELECT key_hash, attempts FROM security_rate_limit'
        );
        self::assertIsArray($row);
        self::assertSame(64, strlen((string) $row['key_hash']));
        self::assertStringNotContainsString(
            'person@example.test',
            implode('|', $row)
        );
    }

    public function testExpiredCountersCanBePruned(): void
    {
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $connection->executeStatement(
            'CREATE TABLE security_rate_limit ('
            . 'key_hash VARCHAR(64) PRIMARY KEY, '
            . 'attempts INTEGER NOT NULL, '
            . 'window_expires_at BIGINT NOT NULL)'
        );

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $limiter = new PersistentRateLimiter($entityManager, 'test-hmac-key');
        $then = new DateTimeImmutable('@1700000000');
        $limiter->consume('scope', 'identifier', 1, 60, $then);

        self::assertSame(
            1,
            $limiter->prune($then->modify('+2 minutes'))
        );
    }
}
