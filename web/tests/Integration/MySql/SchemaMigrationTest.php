<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Doctrine\DBAL\Exception as DbalException;
use Doctrine\Migrations\Configuration\EntityManager\ExistingEntityManager;
use Doctrine\Migrations\Configuration\Migration\PhpFile;
use Doctrine\Migrations\DependencyFactory;
use Shared\Infrastructure\Audit\SecurityAuditTrail;

/**
 * US-058: the MySQL migrations build the complete schema from an empty
 * database, and that schema has the properties production relies on.
 */
final class SchemaMigrationTest extends MySqlTestCase
{
    private const ROOT = __DIR__ . '/../../..';

    /** Tables whose collation is not utf8mb4 on purpose (ASCII hashes only). */
    private const NON_UTF8MB4_TABLES = ['security_audit_head'];

    public function testEveryMigrationFileIsRecordedAsExecuted(): void
    {
        $files = glob(self::ROOT . '/migrations/Version*.php') ?: [];
        $executed = (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM migration');

        self::assertGreaterThan(0, count($files));
        self::assertSame(count($files), $executed);
    }

    public function testNoMigrationIsPending(): void
    {
        $factory = DependencyFactory::fromEntityManager(
            new PhpFile(self::ROOT . '/config/migrations.php'),
            new ExistingEntityManager($this->entityManager()),
        );

        $pending = $factory->getMigrationStatusCalculator()->getNewMigrations();
        $unknown = $factory->getMigrationStatusCalculator()->getExecutedUnavailableMigrations();

        self::assertCount(0, $pending, 'Migrations not executed yet.');
        self::assertCount(0, $unknown, 'Executed migrations without a file.');
    }

    public function testEveryTableUsesInnoDb(): void
    {
        $others = $this->connection()->fetchFirstColumn(
            'SELECT table_name FROM information_schema.tables'
            . " WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND engine <> 'InnoDB'",
        );

        self::assertSame([], $others);
    }

    public function testEveryTableStoresUtf8mb4(): void
    {
        $others = $this->connection()->fetchFirstColumn(
            'SELECT table_name FROM information_schema.tables'
            . " WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"
            . " AND table_collation NOT LIKE 'utf8mb4%' ORDER BY table_name",
        );

        self::assertSame(self::NON_UTF8MB4_TABLES, $others);
    }

    public function testEveryTableHasAPrimaryKey(): void
    {
        $without = $this->connection()->fetchFirstColumn(
            'SELECT t.table_name FROM information_schema.tables t'
            . ' LEFT JOIN information_schema.table_constraints c'
            . ' ON c.table_schema = t.table_schema AND c.table_name = t.table_name'
            . " AND c.constraint_type = 'PRIMARY KEY'"
            . " WHERE t.table_schema = DATABASE() AND t.table_type = 'BASE TABLE'"
            . ' AND c.constraint_name IS NULL',
        );

        self::assertSame([], $without);
    }

    public function testEveryForeignKeyColumnIsIndexed(): void
    {
        $unindexed = $this->connection()->fetchFirstColumn(
            "SELECT CONCAT(k.table_name, '.', k.column_name)"
            . ' FROM information_schema.key_column_usage k'
            . ' LEFT JOIN information_schema.statistics s'
            . ' ON s.table_schema = k.table_schema AND s.table_name = k.table_name'
            . ' AND s.column_name = k.column_name AND s.seq_in_index = 1'
            . ' WHERE k.table_schema = DATABASE() AND k.referenced_table_name IS NOT NULL'
            . ' AND s.index_name IS NULL',
        );

        self::assertSame([], $unindexed);
    }

    public function testSecurityAuditLogIsAppendOnly(): void
    {
        $triggers = $this->connection()->fetchFirstColumn(
            'SELECT trigger_name FROM information_schema.triggers'
            . " WHERE trigger_schema = DATABASE() AND event_object_table = 'security_audit_log'"
            . ' ORDER BY trigger_name',
        );
        self::assertSame(
            ['security_audit_log_no_delete', 'security_audit_log_no_update'],
            $triggers,
        );

        $this->auditTrail()->record('integration.test', 'success', 'system', null, 'schema', null);

        self::assertTrue($this->isRefused("UPDATE security_audit_log SET outcome = 'changed'"));
        self::assertTrue($this->isRefused('DELETE FROM security_audit_log'));
    }

    /** A JSON column of MySQL gives its keys back in its own order: the chain still checks (palier 7, PR 6). */
    public function testTheChainChecksWithMetadataOfSeveralKeys(): void
    {
        $trail = $this->auditTrail();
        $trail->record('integration.test', 'success', 'system', null, 'schema', null, null, ['outcome_code' => 'a', 'n' => 1, 'flag' => true]);

        self::assertGreaterThanOrEqual(1, $trail->verify());
    }

    private function auditTrail(): SecurityAuditTrail
    {
        return new SecurityAuditTrail(
            $this->connection(),
            str_repeat('a', 40),
            [1 => str_repeat('audit-fixture-key-', 2)],
            1,
        );
    }

    private function isRefused(string $statement): bool
    {
        $this->connection()->createSavepoint('refused_statement');

        try {
            $this->connection()->executeStatement($statement);
        } catch (DbalException) {
            $this->connection()->rollbackSavepoint('refused_statement');

            return true;
        }

        return false;
    }
}
