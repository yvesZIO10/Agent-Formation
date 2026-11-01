<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\Title;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Migrations\Sqlite\Version44200;
use Psr\Log\NullLogger;
use RuntimeException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Database\SqliteToMySqlMigrator;
use Shared\Infrastructure\Database\TableCopier;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/**
 * US-059: data of a SQLite installation is copied into the migrated MySQL
 * schema without loss, and the copy is refused whenever it would lose data.
 */
final class SqliteDataMigrationTest extends MySqlTestCase
{
    private const TITLE = 'Dossier été 2026, 日本語, 🚀';

    private string $path;
    private Connection $sqlite;
    private EntityManagerInterface $sqliteManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = sys_get_temp_dir() . '/avatawork-source-' . bin2hex(random_bytes(6)) . '.sqlite';
        $this->sqlite = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->path]);
        $mysqlManager = $this->entityManager();
        $this->sqliteManager = new EntityManager(
            $this->sqlite,
            $mysqlManager->getConfiguration(),
            $mysqlManager->getEventManager(),
        );
        (new SchemaTool($this->sqliteManager))->createSchema(
            $this->sqliteManager->getMetadataFactory()->getAllMetadata(),
        );
    }

    protected function tearDown(): void
    {
        $this->sqlite->close();
        if (is_file($this->path)) {
            unlink($this->path);
        }

        parent::tearDown();
    }

    public function testEntitiesAreCopiedAndReadableFromMySql(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $conversation->setTitle(new Title(self::TITLE));
        $this->sqliteManager->persist($user);
        $this->sqliteManager->persist($conversation);
        $this->sqliteManager->flush();

        $migrator = $this->migrator();
        $report = $migrator->migrate();

        self::assertNotSame([], $report);
        foreach ($report as $line) {
            self::assertSame($line['source'], $line['target'], $line['table']);
        }
        self::assertContains('user', array_column($report, 'table'));
        self::assertSame([], $migrator->orphans());

        $found = $this->entityManager()->find(UserEntity::class, $user->getId());
        self::assertInstanceOf(UserEntity::class, $found);
        self::assertSame('preset-tests@example.test', $found->getEmail()->value);
        self::assertTrue($workspace->getId()->getValue()->equals(
            $found->getCurrentWorkspace()->getId()->getValue(),
        ));

        $copied = $this->entityManager()->find(ConversationEntity::class, $conversation->getId());
        self::assertInstanceOf(ConversationEntity::class, $copied);
        self::assertSame(self::TITLE, $copied->getTitle()->value);
    }

    public function testAuditChainStillVerifiesAfterTheCopy(): void
    {
        $this->runSqliteAuditMigration();
        $audit = $this->auditTrail($this->sqlite);
        $audit->record('auth.login', 'success', 'user', 'user-raw-id', 'session', 'session-raw-id');
        $audit->record('billing.payment', 'verified', 'user', 'user-raw-id', 'order', 'order-raw-id');

        $this->migrator()->migrate();

        self::assertSame(2, $this->auditTrail($this->connection())->verify());
        self::assertSame(
            $this->sqlite->fetchOne('SELECT COUNT(*) FROM security_audit_head'),
            $this->connection()->fetchOne('SELECT COUNT(*) FROM security_audit_head'),
        );
    }

    public function testCopyIsRefusedWhenATableDoesNotExistInMySql(): void
    {
        $this->sqlite->executeStatement('CREATE TABLE legacy_notes (id INTEGER PRIMARY KEY, body TEXT)');
        $this->sqlite->insert('legacy_notes', ['body' => 'kept only in SQLite']);
        $this->persistSourceUser('source-only@example.test');

        $this->assertRefused('legacy_notes (the table does not exist in MySQL)');
        self::assertSame(0, $this->countTargetUsers());
    }

    public function testCopyIsRefusedWhenAColumnWithValuesDoesNotExistInMySql(): void
    {
        $this->persistSourceUser('source-only@example.test');
        $this->sqlite->executeStatement('ALTER TABLE "user" ADD COLUMN legacy_flag VARCHAR(8) DEFAULT NULL');
        $this->sqlite->executeStatement('UPDATE "user" SET legacy_flag = \'yes\'');

        $this->assertRefused('columns missing in MySQL hold values: legacy_flag');
        self::assertSame(0, $this->countTargetUsers());
    }

    public function testEmptyExtraColumnIsIgnored(): void
    {
        $this->persistSourceUser('source-only@example.test');
        $this->sqlite->executeStatement('ALTER TABLE "user" ADD COLUMN legacy_flag VARCHAR(8) DEFAULT NULL');

        $this->migrator()->migrate();

        self::assertSame(1, $this->countTargetUsers());
    }

    public function testCopyIsRefusedWhenMySqlAlreadyHoldsData(): void
    {
        $this->persistSourceUser('source-only@example.test');
        $this->entityManager()->persist($this->user('already-there@example.test'));
        $this->entityManager()->flush();

        $this->assertRefused('user (the MySQL table is not empty)');
        self::assertSame(1, $this->countTargetUsers());
    }

    public function testPlanListsWhatWillBeCopiedWithoutWriting(): void
    {
        $this->persistSourceUser('source-only@example.test');

        $plan = array_column($this->migrator()->plan(), null, 'table');

        self::assertSame(SqliteToMySqlMigrator::COPY, $plan['user']['status']);
        self::assertSame(1, $plan['user']['rows']);
        self::assertSame(SqliteToMySqlMigrator::EMPTY, $plan['library_item']['status']);
        self::assertArrayNotHasKey('migration', $plan);
        self::assertSame(0, $this->countTargetUsers());
    }

    private function migrator(): SqliteToMySqlMigrator
    {
        return new SqliteToMySqlMigrator($this->sqlite, $this->connection(), new TableCopier());
    }

    private function assertRefused(string $reason): void
    {
        try {
            $this->migrator()->migrate();
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Migration refused', $exception->getMessage());
            self::assertStringContainsString($reason, $exception->getMessage());

            return;
        }

        self::fail('The copy should have been refused.');
    }

    private function persistSourceUser(string $email): void
    {
        $this->sqliteManager->persist($this->user($email));
        $this->sqliteManager->flush();
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(new Email($email), new FirstName('Integration'), new LastName('Test'));
    }

    private function countTargetUsers(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM `user`');
    }

    private function auditTrail(Connection $connection): SecurityAuditTrail
    {
        return new SecurityAuditTrail(
            $connection,
            str_repeat('a', 40),
            [1 => str_repeat('audit-fixture-key-', 2)],
            1,
        );
    }

    private function runSqliteAuditMigration(): void
    {
        require_once __DIR__ . '/../../../migrations/sqlite/Version44200.php';

        $migration = new Version44200($this->sqlite, new NullLogger());
        $migration->up($this->sqlite->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $this->sqlite->executeStatement(
                $query->getStatement(),
                $query->getParameters(),
                $query->getTypes(),
            );
        }
    }
}
