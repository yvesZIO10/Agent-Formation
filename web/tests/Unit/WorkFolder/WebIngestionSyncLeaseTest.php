<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use Ai\Application\Services\WebIngestionSyncLeaseService;
use Ai\Application\Services\WebIngestionLeaseLostException;
use Ai\Domain\Entities\WebIngestionJobEntity;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Tests\Support\Fixtures;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class WebIngestionSyncLeaseTest extends TestCase
{
    public function testDatabaseLeaseFencesStalePollerWritesAndRelease(): void
    {
        [$job, $connection, $leases] = $this->fixture();

        $firstToken = $leases->acquire($job);
        self::assertNotNull($firstToken);
        self::assertNull($leases->acquire($job));
        self::assertTrue($leases->renew($job, $firstToken));

        $connection->update(
            'web_ingestion_job',
            ['sync_lease_expires_at' => '2000-01-01 00:00:00'],
            ['id' => Uuid::fromString((string) $job->getId())->getBytes()],
            ['id' => ParameterType::BINARY],
        );
        $secondToken = $leases->acquire($job);
        self::assertNotNull($secondToken);
        self::assertNotSame($firstToken, $secondToken);

        self::assertFalse($leases->publish(
            $job,
            $firstToken,
            WebIngestionJobEntity::STATUS_COMPLETED,
            99,
            ['stale' => true],
        ));
        $leases->release($job, $firstToken);
        self::assertSame(
            $secondToken,
            $connection->fetchOne(
                'SELECT sync_lease_token FROM web_ingestion_job WHERE id = ?',
                [Uuid::fromString((string) $job->getId())->getBytes()],
                [ParameterType::BINARY],
            ),
        );

        $job->markRunning('provider-job', 3);
        try {
            $leases->persistRecoveredLaunch($job, $firstToken);
            self::fail('A stale launch recovery must lose the fence.');
        } catch (WebIngestionLeaseLostException) {
        }
        $leases->persistRecoveredLaunch($job, $secondToken);
        self::assertSame(
            'provider-job',
            $connection->fetchOne(
                'SELECT provider_job_id FROM web_ingestion_job WHERE id = ?',
                [Uuid::fromString((string) $job->getId())->getBytes()],
                [ParameterType::BINARY],
            ),
        );

        self::assertTrue($leases->publish(
            $job,
            $secondToken,
            WebIngestionJobEntity::STATUS_COMPLETED,
            3,
            ['ingested' => 1],
        ));
        self::assertSame(
            WebIngestionJobEntity::STATUS_COMPLETED,
            $connection->fetchOne(
                'SELECT status FROM web_ingestion_job WHERE id = ?',
                [Uuid::fromString((string) $job->getId())->getBytes()],
                [ParameterType::BINARY],
            ),
        );
        $leases->release($job, $secondToken);
        self::assertNull($connection->fetchOne(
            'SELECT sync_lease_token FROM web_ingestion_job WHERE id = ?',
            [Uuid::fromString((string) $job->getId())->getBytes()],
            [ParameterType::BINARY],
        ));
    }

    /**
     * @return array{
     *   WebIngestionJobEntity,
     *   Connection,
     *   WebIngestionSyncLeaseService
     * }
     */
    private function fixture(): array
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Research',
            $user,
        );
        $job = new WebIngestionJobEntity(
            $workspace,
            $user,
            $folder,
            'https://example.com',
            1,
        );
        $job->markLaunching('provider-request');
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $connection->executeStatement(<<<'SQL'
CREATE TABLE web_ingestion_job (
 id BLOB PRIMARY KEY,
 status VARCHAR(32) NOT NULL,
 provider_job_id VARCHAR(255) NULL,
 credits_used INTEGER NOT NULL DEFAULT 0,
 metadata TEXT NULL,
 updated_at DATETIME NULL,
 sync_lease_token VARCHAR(64) NULL,
 sync_lease_expires_at DATETIME NULL
)
SQL);
        $connection->insert('web_ingestion_job', [
            'id' => Uuid::fromString((string) $job->getId())->getBytes(),
            'status' => WebIngestionJobEntity::STATUS_LAUNCHING,
            'provider_job_id' => null,
            'credits_used' => 0,
            'metadata' => '{}',
        ], ['id' => ParameterType::BINARY]);
        $entityManager = $this->createMock(
            EntityManagerInterface::class,
        );
        $entityManager->method('getConnection')
            ->willReturn($connection);

        return [
            $job,
            $connection,
            new WebIngestionSyncLeaseService($entityManager),
        ];
    }
}
