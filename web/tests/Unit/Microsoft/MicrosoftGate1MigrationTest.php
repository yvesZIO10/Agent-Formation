<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Doctrine\DBAL\DriverManager;
use Migrations\Sqlite\Version44900;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class MicrosoftGate1MigrationTest extends TestCase
{
    public function testSqliteUpgradePreservesLocalAccountsAndAddsEquivalentGateOneSchema(): void
    {
        require_once dirname(__DIR__, 3) . '/migrations/sqlite/Version44900.php';
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE user (id BLOB NOT NULL PRIMARY KEY, email VARCHAR(255) NOT NULL, first_name VARCHAR(255) NOT NULL)');
        $connection->executeStatement('CREATE UNIQUE INDEX UNIQ_USER_EMAIL ON user (email)');
        $connection->executeStatement('CREATE TABLE workspace (id BLOB NOT NULL PRIMARY KEY, owner_id BLOB DEFAULT NULL)');
        $connection->executeStatement('CREATE TABLE workspace_user (workspace_id BLOB NOT NULL, user_id BLOB NOT NULL, PRIMARY KEY (workspace_id, user_id))');
        $connection->executeStatement('CREATE TABLE oauth_transaction (state_hash VARCHAR(64) NOT NULL PRIMARY KEY, intent VARCHAR(8) NOT NULL)');

        $userId = random_bytes(16);
        $workspaceId = random_bytes(16);
        $connection->insert('user', ['id' => $userId, 'email' => 'local@example.test', 'first_name' => 'Local']);
        $connection->insert('workspace', ['id' => $workspaceId, 'owner_id' => $userId]);

        $migration = new Version44900($connection, new NullLogger());
        $migration->up($connection->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }

        $schema = $connection->createSchemaManager();
        $userColumns = $schema->listTableColumns('user');
        self::assertFalse($userColumns['email']->getNotnull());
        self::assertArrayHasKey('account_origin', $userColumns);
        self::assertSame('local', $connection->fetchOne('SELECT account_origin FROM user WHERE id = ?', [$userId]));
        $connection->insert('user', ['id' => random_bytes(16), 'email' => null, 'first_name' => 'Managed', 'account_origin' => 'microsoft_managed']);

        foreach (
            [
            'microsoft_tenant_connection',
            'microsoft_workspace_identity',
            'microsoft_group_role_binding',
            'microsoft_enterprise_onboarding',
            'workspace_membership',
            ] as $table
        ) {
            self::assertTrue($schema->tablesExist([$table]), 'Missing SQLite table ' . $table);
        }
        self::assertSame('manager', $connection->fetchOne('SELECT role FROM workspace_membership WHERE workspace_id = ?', [$workspaceId]));
        self::assertArrayHasKey('expected_workspace_id', $schema->listTableColumns('oauth_transaction'));
        self::assertArrayHasKey('expected_tenant_id', $schema->listTableColumns('oauth_transaction'));
    }

    public function testMysqlAndSqliteMigrationsCoverTheSameGateOneTables(): void
    {
        $root = dirname(__DIR__, 3);
        $mysql = file_get_contents($root . '/migrations/mysql/Version44900.php');
        $sqlite = file_get_contents($root . '/migrations/sqlite/Version44900.php');
        self::assertIsString($mysql);
        self::assertIsString($sqlite);

        foreach (
            [
            'microsoft_tenant_connection',
            'microsoft_workspace_identity',
            'microsoft_group_role_binding',
            'microsoft_enterprise_onboarding',
            'workspace_membership',
            'account_origin',
            'expected_workspace_id',
            'expected_tenant_id',
            ] as $artifact
        ) {
            self::assertStringContainsString($artifact, $mysql);
            self::assertStringContainsString($artifact, $sqlite);
        }
        self::assertStringNotContainsString('UUID_TO_BIN(', $mysql);
        self::assertStringContainsString("UNHEX(REPLACE(UUID(), '-', ''))", $mysql);
    }
}
