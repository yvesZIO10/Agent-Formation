<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Doctrine\DBAL\DriverManager;
use Migrations\Sqlite\Version46200;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class RagOperationFenceMigrationTest extends TestCase
{
    public function testUpgradeBackfillsOnlyLatestMatchingOperationAndPreservesStaleSources(): void
    {
        require_once dirname(__DIR__, 3) . '/migrations/sqlite/Version46200.php';
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE rag_remote_document (id VARCHAR(36) PRIMARY KEY, workspace_id VARCHAR(36), assistant_id VARCHAR(36), status VARCHAR(24))');
        $db->executeStatement('CREATE TABLE rag_remote_operation (id VARCHAR(36) PRIMARY KEY, document_id VARCHAR(36), workspace_id VARCHAR(36), assistant_id VARCHAR(36), created_at DATETIME, idempotency_key VARCHAR(128))');
        foreach (['indexing', 'deleting', 'stale', 'ready'] as $status) {
            $db->insert('rag_remote_document', ['id' => $status, 'workspace_id' => 'ws', 'assistant_id' => 'a', 'status' => $status]);
        }
        foreach ([['old', 'indexing', 'ws', 'a', '2026-09-01', 'old-key'], ['new', 'indexing', 'ws', 'a', '2026-09-02', 'new-key'], ['cross', 'indexing', 'other', 'a', '2026-09-03', 'cross-key'], ['delete', 'deleting', 'ws', 'a', '2026-09-02', 'delete-key'], ['stale', 'stale', 'ws', 'a', '2026-09-02', 'stale-key']] as $row) {
            $db->insert('rag_remote_operation', array_combine(['id', 'document_id', 'workspace_id', 'assistant_id', 'created_at', 'idempotency_key'], $row));
        }
        $migration = new Version46200($db, new NullLogger());
        $migration->up($db->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $sql) {
            $db->executeStatement($sql->getStatement());
        }
        self::assertSame('new-key', $db->fetchOne("SELECT active_operation_id FROM rag_remote_document WHERE id = 'indexing'"));
        self::assertSame('delete-key', $db->fetchOne("SELECT active_operation_id FROM rag_remote_document WHERE id = 'deleting'"));
        self::assertNull($db->fetchOne("SELECT active_operation_id FROM rag_remote_document WHERE id = 'stale'"));
        self::assertNull($db->fetchOne("SELECT active_operation_id FROM rag_remote_document WHERE id = 'ready'"));
        self::assertSame(4, (int) $db->fetchOne('SELECT COUNT(*) FROM rag_remote_document'));
    }
}
