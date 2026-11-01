<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Operations;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Watch\Infrastructure\Repositories\DoctrineOrm\WatchRunQuotaStore;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WatchRunQuotaStoreTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $this->connection->executeStatement(
            'CREATE TABLE watch (id BLOB PRIMARY KEY, workspace_id BLOB NOT NULL)',
        );
        $this->connection->executeStatement(
            'CREATE TABLE watch_run ('
            . 'watch_id BLOB NOT NULL, '
            . 'provider_credits_reserved REAL NOT NULL, '
            . 'provider_credits_committed REAL NOT NULL, '
            . 'quota_period_start DATETIME NOT NULL'
            . ')',
        );
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        parent::tearDown();
    }

    public function testUsageIsScopedByBinaryWorkspaceAndUtcPeriod(): void
    {
        $workspace = $this->workspace('quota-owner@example.test');
        $otherWorkspace = $this->workspace('quota-other@example.test');
        $period = new DateTimeImmutable('2026-07-01 00:00:00 UTC');

        $this->insertUsage($workspace, $period, 2.0, 1.0);
        $this->insertUsage($otherWorkspace, $period, 99.0, 99.0);
        $this->insertUsage(
            $workspace,
            $period->modify('-1 month'),
            50.0,
            50.0,
        );

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->connection);

        self::assertSame(
            ['reserved' => 2.0, 'committed' => 1.0],
            (new WatchRunQuotaStore($entityManager))
                ->usageForPeriod($period, $workspace),
        );
    }

    private function workspace(string $email): WorkspaceEntity
    {
        return (new UserEntity(
            new Email($email),
            new FirstName('Quota'),
            new LastName('Owner'),
        ))->getCurrentWorkspace();
    }

    private function insertUsage(
        WorkspaceEntity $workspace,
        DateTimeImmutable $period,
        float $reserved,
        float $committed,
    ): void {
        $watchId = random_bytes(16);
        $this->connection->insert(
            'watch',
            [
                'id' => $watchId,
                'workspace_id' => $workspace->getId()->getValue()->getBytes(),
            ],
            [
                'id' => Types::BINARY,
                'workspace_id' => Types::BINARY,
            ],
        );
        $this->connection->insert(
            'watch_run',
            [
                'watch_id' => $watchId,
                'provider_credits_reserved' => $reserved,
                'provider_credits_committed' => $committed,
                'quota_period_start' => $period,
            ],
            [
                'watch_id' => Types::BINARY,
                'provider_credits_reserved' => Types::FLOAT,
                'provider_credits_committed' => Types::FLOAT,
                'quota_period_start' => Types::DATETIME_IMMUTABLE,
            ],
        );
    }
}
