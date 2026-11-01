<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Application;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Container;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Rag\Domain\Entities\RagRemoteOperationEntity;
use Rag\Infrastructure\Repositories\DoctrineOrm\RagRemoteOperationRepository;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Bootstrappers\DoctrineBootstrapper;

final class RagRemoteOperationRepositoryTest extends TestCase
{
    /** @dataProvider dueOperationScenarios */
    public function testDueOperationIsFoundForBinaryWorkspaceIdOnSqlite(string $status, string $updatedOffset, int $expected, ?string $documentStatus = null, bool $active = true): void
    {
        $previous = [
            'DB_DRIVER' => $_ENV['DB_DRIVER'] ?? null,
            'SQLITE_PATH' => $_ENV['SQLITE_PATH'] ?? null,
        ];
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['SQLITE_PATH'] = ':memory:';

        try {
            $entityManager = $this->entityManager();
            $connection = $entityManager->getConnection();
            $this->createMinimalSchema($connection);

            $workspaceId = new Id('019f50c7-4ab7-713a-8f0f-5938eed88492');
            $operationId = new Id('019f50c7-4ab7-713a-8f0f-5938eed88493');
            $assistantId = new Id('019f50c7-4ab7-713a-8f0f-5938eed88494');
            $now = new DateTimeImmutable('2026-08-29 12:00:00');

            $connection->insert('workspace', [
                'id' => $workspaceId->getValue(),
            ], [
                'id' => UuidBinaryType::NAME,
            ]);
            $connection->insert('rag_remote_operation', [
                'id' => $operationId->getValue(),
                'workspace_id' => $workspaceId->getValue(),
                'assistant_id' => $assistantId->getValue(),
                'document_id' => null,
                'provider_operation_id' => 'provider-operation',
                'type' => 'upsert_file',
                'status' => $status,
                'idempotency_key' => 'binary-workspace-regression',
                'attempt_count' => 1,
                'ingestion_units' => null,
                'next_attempt_at' => null,
                'error_code' => null,
                'created_at' => $now,
                'updated_at' => $now->modify($updatedOffset),
                'completed_at' => null,
            ], [
                'id' => UuidBinaryType::NAME,
                'workspace_id' => UuidBinaryType::NAME,
                'assistant_id' => UuidBinaryType::NAME,
                'created_at' => Types::DATETIME_IMMUTABLE,
                'updated_at' => Types::DATETIME_IMMUTABLE,
            ]);

            if ($documentStatus !== null) {
                $connection->insert('rag_remote_document', ['id'=>$operationId->getValue(), 'status'=>$documentStatus, 'active_operation_id'=>$active ? 'binary-workspace-regression' : 'newer-operation'], ['id'=>UuidBinaryType::NAME]);
                $connection->executeStatement('UPDATE rag_remote_operation SET document_id = ? WHERE id = ?', [$operationId->getValue(), $operationId->getValue()], [UuidBinaryType::NAME, UuidBinaryType::NAME]);
            }
            $repository = new RagRemoteOperationRepository($entityManager);
            $due = $repository->findDueForWorkspace($workspaceId, $now, 10);

            self::assertCount($expected, $due);
            if ($expected > 0) {
                self::assertInstanceOf(RagRemoteOperationEntity::class, $due[0]);
                self::assertTrue($operationId->equals($due[0]->getId()));
            }
            $entityManager->close();
        } finally {
            foreach ($previous as $key => $value) {
                if ($value === null) {
                    unset($_ENV[$key]);
                    continue;
                }
                $_ENV[$key] = $value;
            }
        }
    }

    public function testMaintenanceKeysetQueriesUseBinaryIdsAndExcludeDisabledConnections(): void
    {
        $previous = ['DB_DRIVER' => $_ENV['DB_DRIVER'] ?? null, 'SQLITE_PATH' => $_ENV['SQLITE_PATH'] ?? null];
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['SQLITE_PATH'] = ':memory:';
        try {
            $em = $this->entityManager();
            $db = $em->getConnection();
            $db->executeStatement('CREATE TABLE workspace (id BLOB PRIMARY KEY NOT NULL)');
            $ragMeta = $em->getClassMetadata(\Rag\Domain\Entities\RagWorkspaceConnectionEntity::class);
            $tenantMeta = $em->getClassMetadata(\Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity::class);
            (new \Doctrine\ORM\Tools\SchemaTool($em))->createSchema([$ragMeta, $tenantMeta]);
            $owner = new \User\Domain\Entities\UserEntity(new \User\Domain\ValueObjects\Email('paging@example.test'), new \User\Domain\ValueObjects\FirstName('Page'), new \User\Domain\ValueObjects\LastName('Test'));
            $ragIds = [];
            $tenantIds = [];
            for ($i = 0; $i < 62; $i++) {
                $workspace = $owner->createWorkspace(new \Workspace\Domain\ValueObjects\Name('Page ' . $i));
                $db->insert('workspace', ['id' => $workspace->getId()->getValue()], ['id' => UuidBinaryType::NAME]);
                $rag = new \Rag\Domain\Entities\RagWorkspaceConnectionEntity($workspace);
                $rag->configure($i !== 61);
                $tenant = new \Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity($workspace, new \Microsoft\Domain\ValueObjects\MicrosoftTenantId('11111111-1111-4111-8111-111111111111'));
                if ($i < 21) { $tenant->activate(); }
                foreach ([[$rag, $ragMeta], [$tenant, $tenantMeta]] as [$entity, $metadata]) {
                    $values = ['workspace_id' => $workspace->getId()->getValue()->getBytes()];
                    foreach ($metadata->fieldMappings as $fieldName => $mapping) {
                        $value = $metadata->getFieldValue($entity, $fieldName);
                        if ($value instanceof \BackedEnum) { $value = $value->value; }
                        $values[$mapping->columnName] = $db->convertToDatabaseValue($value, $mapping->type);
                    }
                    $db->insert($metadata->getTableName(), $values, ['id' => \Doctrine\DBAL\ParameterType::BINARY, 'workspace_id' => \Doctrine\DBAL\ParameterType::BINARY]);
                }
                if ($i !== 61) { $ragIds[] = (string) $rag->getId(); }
                if ($i < 21) { $tenantIds[] = (string) $tenant->getId(); }
            }
            sort($ragIds);
            sort($tenantIds);
            $ragRepo = new \Rag\Infrastructure\Repositories\DoctrineOrm\RagWorkspaceConnectionRepository($em);
            $first = $ragRepo->listEnabledAfter(null, 50);
            $second = $ragRepo->listEnabledAfter($first[49]->getId(), 50);
            self::assertCount(50, $first);
            self::assertCount(11, $second);
            self::assertSame($ragIds, array_map(static fn ($item) => (string) $item->getId(), [...$first, ...$second]));
            $tenantRepo = new \Microsoft\Infrastructure\Repositories\DoctrineOrm\MicrosoftTenantConnectionRepository($em);
            $first = $tenantRepo->listActiveAfter(null, 20);
            $second = $tenantRepo->listActiveAfter($first[19]->getId(), 20);
            self::assertCount(20, $first);
            self::assertCount(1, $second);
            self::assertSame($tenantIds, array_map(static fn ($item) => (string) $item->getId(), [...$first, ...$second]));
        } finally {
            foreach ($previous as $key => $value) {
                if ($value === null) { unset($_ENV[$key]); } else { $_ENV[$key] = $value; }
            }
        }
    }

    public static function dueOperationScenarios(): array
    {
        return [
            ['processing', '+0 seconds', 1],
            ['pending', '-6 minutes', 1],
            ['pending', '-1 minute', 0],
            ['completed', '-1 day', 0],
            ['completed', '-1 day', 1, 'indexing'],
            ['failed', '-1 day', 1, 'unknown_outcome'],
            ['completed', '-1 day', 0, 'stale'],
            ['completed', '-1 day', 0, 'indexing', false],
        ];
    }

    private function entityManager(): EntityManagerInterface
    {
        $container = new Container();
        $application = new Application($container, true);
        (new DoctrineBootstrapper(
            $application,
            $this->createMock(CacheItemPoolInterface::class),
            dirname(__DIR__, 3) . '/src',
            sys_get_temp_dir(),
            true,
            false,
        ))->bootstrap();

        return $container->get(EntityManagerInterface::class);
    }

    private function createMinimalSchema(Connection $connection): void
    {
        $connection->executeStatement('CREATE TABLE workspace (id BLOB PRIMARY KEY NOT NULL)');
        $connection->executeStatement('CREATE TABLE rag_remote_document (id BLOB PRIMARY KEY NOT NULL, status VARCHAR(24), active_operation_id VARCHAR(128))');
        $connection->executeStatement(
            <<<'SQL'
                CREATE TABLE rag_remote_operation (
                    id BLOB PRIMARY KEY NOT NULL,
                    workspace_id BLOB NOT NULL,
                    assistant_id BLOB NOT NULL,
                    document_id BLOB DEFAULT NULL,
                    provider_operation_id VARCHAR(128) DEFAULT NULL,
                    type VARCHAR(24) NOT NULL,
                    status VARCHAR(24) NOT NULL,
                    idempotency_key VARCHAR(128) NOT NULL,
                    attempt_count INTEGER NOT NULL,
                    ingestion_units INTEGER DEFAULT NULL,
                    next_attempt_at DATETIME DEFAULT NULL,
                    error_code VARCHAR(64) DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    completed_at DATETIME DEFAULT NULL
                )
                SQL,
        );
    }
}
