<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use PHPUnit\Framework\TestCase;

final class MicrosoftLoginV2MigrationTest extends TestCase
{
    public function testMysqlAndSqliteMigrationsUseTheImmutableTenantObjectSubject(): void
    {
        foreach (['mysql', 'sqlite'] as $driver) {
            $migration = $this->migration($driver);

            self::assertStringContainsString("'microsoft'", $migration);
            self::assertStringContainsString("tenant_id", $migration);
            self::assertStringContainsString("object_id", $migration);
            self::assertStringContainsString("subject_conflict", $migration);
            self::assertStringContainsString("user_conflict", $migration);
            self::assertStringContainsString("ambiguous_identity", $migration);
            self::assertStringNotContainsString("f.email_at_link = u.email", $migration);
        }
    }

    public function testRollbackRetainsFederatedLoginIdentities(): void
    {
        foreach (['mysql', 'sqlite'] as $driver) {
            $migration = $this->migration($driver);

            self::assertStringNotContainsString('DELETE FROM federated_identity', $migration);
            self::assertStringContainsString('DROP TABLE microsoft_identity_migration_issue', $migration);
        }
    }

    private function migration(string $driver): string
    {
        return (string) file_get_contents(
            dirname(__DIR__, 3) . '/migrations/' . $driver . '/Version45700.php',
        );
    }
}
