<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use User\Infrastructure\Privacy\PrivacyDatabaseEraser;
use User\Infrastructure\Privacy\PrivacyErasureAssetStore;

/**
 * C2-39: the erasure purges an explicit list of tables. A table that carries
 * a workspace_id without being classified stops the erasure instead of being
 * purged, or kept, by accident. Before this correction every table with a
 * workspace_id column was purged, whatever it held.
 */
final class PrivacyErasureClassificationTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach (
            [
                'CREATE TABLE user (id BLOB PRIMARY KEY, email VARCHAR(255) NOT NULL)',
                'CREATE TABLE workspace (id BLOB PRIMARY KEY, owner_id BLOB NOT NULL)',
                'CREATE TABLE workspace_user (workspace_id BLOB NOT NULL, user_id BLOB NOT NULL)',
                'CREATE TABLE subscription (id BLOB PRIMARY KEY, workspace_id BLOB NOT NULL)',
                'CREATE TABLE library_item (id BLOB PRIMARY KEY, workspace_id BLOB NOT NULL'
                . ', user_id BLOB, visibility INTEGER)',
                'CREATE TABLE privacy_erasure_request (id BLOB PRIMARY KEY, workspace_id BLOB)',
                'CREATE TABLE privacy_erasure_asset (id BLOB PRIMARY KEY'
                . ', request_id BLOB NOT NULL, kind VARCHAR(24) NOT NULL'
                . ', target_id VARCHAR(36) NOT NULL, storage VARCHAR(255)'
                . ', object_key VARCHAR(255), status VARCHAR(24) NOT NULL'
                . ', completed_at DATETIME, UNIQUE(request_id, kind, target_id))',
            ] as $statement
        ) {
            $this->connection->executeStatement($statement);
        }
    }

    public function testEveryTableWithAWorkspaceIsClassifiedInTheTestSchema(): void
    {
        self::assertSame([], $this->eraser()->unclassifiedWorkspaceTables());
    }

    public function testATableWithAWorkspaceThatIsNotClassifiedIsReported(): void
    {
        $this->connection->executeStatement(
            'CREATE TABLE brand_new_feature (id BLOB PRIMARY KEY, workspace_id BLOB NOT NULL, secret TEXT)'
        );

        self::assertSame(['brand_new_feature'], $this->eraser()->unclassifiedWorkspaceTables());
    }

    public function testTheErasureRefusesToRunWhileATableIsNotClassified(): void
    {
        $this->connection->executeStatement(
            'CREATE TABLE brand_new_feature (id BLOB PRIMARY KEY, workspace_id BLOB NOT NULL, secret TEXT)'
        );
        $this->connection->executeStatement(
            "INSERT INTO brand_new_feature (id, workspace_id, secret) VALUES (X'01', X'02', 'kept')"
        );

        try {
            $this->eraser()->deletePrivateData(Uuid::uuid7()->toString(), Uuid::uuid7()->getBytes());
            self::fail('The erasure ran with an unclassified table.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('brand_new_feature', $exception->getMessage());
        }

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM brand_new_feature'));
    }

    private function eraser(): PrivacyDatabaseEraser
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->connection);

        return new PrivacyDatabaseEraser($entityManager, new PrivacyErasureAssetStore($this->connection));
    }
}
