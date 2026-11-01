<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use PHPUnit\Framework\TestCase;

final class MicrosoftGate5MigrationTest extends TestCase
{
    public function testMysqlAndSqliteMigrationsRemainEquivalent(): void
    {
        $root = dirname(__DIR__, 3);
        $mysql = (string) file_get_contents($root . '/migrations/mysql/Version45300.php');
        $sqlite = (string) file_get_contents($root . '/migrations/sqlite/Version45300.php');
        foreach (['sharepoint_write_confirmation', 'sharepoint_write_operation', 'UNIQ_SP_WRITE_IDEMPOTENCY', 'upload_session_ciphertext', 'upload_session_key_version'] as $name) {
            self::assertStringContainsString($name, $mysql);
            self::assertStringContainsString($name, $sqlite);
        }
    }
}
