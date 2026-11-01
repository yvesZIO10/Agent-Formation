<?php

declare(strict_types=1);

namespace Tests\Unit\ClientPresentation;

use PHPUnit\Framework\TestCase;

final class ClientPresentationMigrationSchemaTest extends TestCase
{
    public function testFreshInstallMigrationsUseUniqueTokenIndexes(): void
    {
        $root = dirname(__DIR__, 3);
        $mysql = file_get_contents($root . '/migrations/mysql/Version42500.php') ?: '';
        $sqlite = file_get_contents($root . '/migrations/sqlite/Version42500.php') ?: '';

        self::assertStringContainsString('UNIQUE INDEX UNIQ_CLIENT_PRESENTATION_PUBLIC_TOKEN', $mysql);
        self::assertStringContainsString('UNIQUE INDEX UNIQ_CLIENT_PRESENTATION_RECIPIENT_TOKEN', $mysql);
        self::assertStringContainsString('CREATE UNIQUE INDEX UNIQ_CLIENT_PRESENTATION_PUBLIC_TOKEN', $sqlite);
        self::assertStringContainsString('CREATE UNIQUE INDEX UNIQ_CLIENT_PRESENTATION_RECIPIENT_TOKEN', $sqlite);
    }

    public function testFollowUpMigrationsUpgradeExistingIndexesIdempotently(): void
    {
        $root = dirname(__DIR__, 3);
        $mysql = file_get_contents($root . '/migrations/mysql/Version42501.php') ?: '';
        $sqlite = file_get_contents($root . '/migrations/sqlite/Version42501.php') ?: '';

        self::assertStringContainsString('DROP INDEX IDX_CLIENT_PRESENTATION_PUBLIC_TOKEN', $mysql);
        self::assertStringContainsString('CREATE UNIQUE INDEX UNIQ_CLIENT_PRESENTATION_PUBLIC_TOKEN', $mysql);
        self::assertStringContainsString('DROP INDEX IF EXISTS IDX_CLIENT_PRESENTATION_PUBLIC_TOKEN', $sqlite);
        self::assertStringContainsString(
            'CREATE UNIQUE INDEX IF NOT EXISTS UNIQ_CLIENT_PRESENTATION_PUBLIC_TOKEN',
            $sqlite
        );
    }

    public function testReviewCapabilityMigrationIsAdditiveAndScrubsLegacySecrets(): void
    {
        $root = dirname(__DIR__, 3);
        $mysql = file_get_contents($root . '/migrations/mysql/Version43900.php') ?: '';
        $sqlite = file_get_contents($root . '/migrations/sqlite/Version43900.php') ?: '';

        foreach ([$mysql, $sqlite] as $migration) {
            self::assertStringContainsString('review_approved_token_digest', $migration);
            self::assertStringContainsString('review_changes_token_digest', $migration);
            self::assertStringContainsString('review_token_expires_at', $migration);
            self::assertStringContainsString('review_token_consumed_at', $migration);
            self::assertStringContainsString('review_version', $migration);
            self::assertStringContainsString("hash('sha256', \$token)", $migration);
            self::assertStringContainsString('legacy-redacted', $migration);
            self::assertStringNotContainsString('DROP TABLE client_presentation_recipient', $migration);
        }
    }
}
