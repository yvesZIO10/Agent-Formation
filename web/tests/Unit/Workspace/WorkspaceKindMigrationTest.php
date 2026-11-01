<?php

declare(strict_types=1);

namespace Tests\Unit\Workspace;

use Doctrine\DBAL\DriverManager;
use Migrations\Sqlite\Version45800;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class WorkspaceKindMigrationTest extends TestCase
{
    public function testSqliteMigrationClassifiesConservativelyWithoutDeletingKnowledgeData(): void
    {
        require_once dirname(__DIR__, 3) . '/migrations/sqlite/Version45800.php';
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE workspace (id VARCHAR(36) PRIMARY KEY, name VARCHAR(50) NOT NULL)');
        $db->executeStatement('CREATE TABLE workspace_user (workspace_id VARCHAR(36), user_id VARCHAR(36))');
        $db->executeStatement('CREATE TABLE workspace_invitation (workspace_id VARCHAR(36), id VARCHAR(36))');
        $db->executeStatement('CREATE TABLE microsoft_tenant_connection (workspace_id VARCHAR(36), id VARCHAR(36))');
        $db->executeStatement('CREATE TABLE rag_workspace_connection (workspace_id VARCHAR(36), id VARCHAR(36))');
        $db->executeStatement('CREATE TABLE sharepoint_source_scope (workspace_id VARCHAR(36), id VARCHAR(36))');

        foreach (
            [
            ['personal-clean', 'Personal'],
            ['personal-member', 'Personal'],
            ['personal-knowledge', 'Personal'],
            ['renamed-personal', 'Mon espace'],
            ] as [$id, $name]
        ) {
            $db->insert('workspace', ['id' => $id, 'name' => $name]);
        }
        $db->insert('workspace_user', ['workspace_id' => 'personal-member', 'user_id' => 'member']);
        $db->insert('rag_workspace_connection', ['workspace_id' => 'personal-knowledge', 'id' => 'rag']);

        $migration = new Version45800($db, new NullLogger());
        $migration->up($db->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }

        self::assertSame(['personal', 0], $this->classification($db, 'personal-clean'));
        self::assertSame(['shared', 1], $this->classification($db, 'personal-member'));
        self::assertSame(['personal', 1], $this->classification($db, 'personal-knowledge'));
        self::assertSame(['shared', 0], $this->classification($db, 'renamed-personal'));
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM rag_workspace_connection'));
    }

    public function testMysqlAndSqliteMigrationsCarryTheSameClassificationContract(): void
    {
        foreach (['mysql', 'sqlite'] as $dialect) {
            $source = (string) file_get_contents(
                dirname(__DIR__, 3) . '/migrations/' . $dialect . '/Version45800.php',
            );
            $artifacts = [
                'kind_review_required',
                'workspace_user',
                'workspace_invitation',
                'microsoft_tenant_connection',
                'rag_workspace_connection',
                'sharepoint_source_scope',
            ];
            foreach ($artifacts as $artifact) {
                self::assertStringContainsString($artifact, $source);
            }
            self::assertStringNotContainsString('DELETE FROM', $source);
        }
    }

    /** @return array{string,int} */
    private function classification(\Doctrine\DBAL\Connection $db, string $id): array
    {
        $row = $db->fetchAssociative('SELECT kind, kind_review_required FROM workspace WHERE id = ?', [$id]);

        return [(string) $row['kind'], (int) $row['kind_review_required']];
    }
}
