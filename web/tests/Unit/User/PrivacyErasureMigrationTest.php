<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\Migrations\AbstractMigration;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final class PrivacyErasureMigrationTest extends TestCase
{
    public function testSqliteMigrationCreatesDurablePrivacySchema(): void
    {
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $connection->executeStatement(
            'CREATE TABLE user (id BLOB NOT NULL PRIMARY KEY)'
        );

        $this->executeMigration(
            $connection,
            $this->migration($connection, 'Version44100')
        );
        $this->executeMigration(
            $connection,
            $this->migration($connection, 'Version44400')
        );

        $schema = $connection->createSchemaManager();
        self::assertTrue($schema->tablesExist([
            'privacy_erasure_request',
            'privacy_erasure_outbox',
            'privacy_erasure_asset',
            'privacy_legal_hold',
        ]));
        self::assertArrayHasKey(
            'erased_at',
            $schema->listTableColumns('user')
        );
        self::assertArrayHasKey(
            'subject_digest',
            $schema->listTableColumns('privacy_erasure_request')
        );
        self::assertArrayHasKey(
            'locked_at',
            $schema->listTableColumns('privacy_erasure_outbox')
        );
        self::assertArrayHasKey(
            'object_key',
            $schema->listTableColumns('privacy_erasure_asset')
        );
        self::assertArrayHasKey(
            'expires_at',
            $schema->listTableColumns('privacy_legal_hold')
        );
        self::assertArrayHasKey(
            'released_at',
            $schema->listTableColumns('privacy_legal_hold')
        );
        self::assertTrue(
            $schema->listTableIndexes('privacy_legal_hold')
                ['uniq_privacy_legal_hold_subject']->isUnique()
        );

        $connection->close();
    }

    public function testUniquenessUpgradeRefusesAmbiguousHoldHistory(): void
    {
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $connection->executeStatement(
            'CREATE TABLE user (id BLOB NOT NULL PRIMARY KEY)'
        );
        $this->executeMigration(
            $connection,
            $this->migration($connection, 'Version44100')
        );

        foreach (['litigation', 'regulatory'] as $reason) {
            $connection->insert('privacy_legal_hold', [
                'id' => Uuid::uuid4()->getBytes(),
                'subject_digest' => str_repeat('a', 64),
                'reason_code' => $reason,
                'policy_version' => 'retention-v1',
                'is_active' => true,
                'decided_at' => '2026-07-15 12:00:00',
                'expires_at' => null,
                'released_at' => null,
            ]);
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Duplicate privacy legal holds require manual reconciliation.'
        );
        $this->migration($connection, 'Version44400')->up(
            $connection->createSchemaManager()->introspectSchema()
        );
    }

    private function executeMigration(
        Connection $connection,
        AbstractMigration $migration,
    ): void {
        $migration->up($connection->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement(
                $query->getStatement(),
                $query->getParameters(),
                $query->getTypes()
            );
        }
    }

    private function migration(
        Connection $connection,
        string $version,
    ): AbstractMigration {
        if (preg_match('/\AVersion[0-9]+\z/D', $version) !== 1) {
            throw new RuntimeException('Invalid migration fixture.');
        }
        require_once dirname(__DIR__, 3)
            . '/migrations/sqlite/' . $version . '.php';

        $className = 'Migrations\\Sqlite\\' . $version;
        if (!is_subclass_of($className, AbstractMigration::class)) {
            throw new RuntimeException('Invalid migration fixture.');
        }

        return new $className($connection, new NullLogger());
    }
}
