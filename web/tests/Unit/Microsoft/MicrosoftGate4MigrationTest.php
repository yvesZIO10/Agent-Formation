<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use PHPUnit\Framework\TestCase;

final class MicrosoftGate4MigrationTest extends TestCase
{
    public function testMysqlAndSqliteMigrationsStayStructurallyEquivalent(): void
    {
        $root = dirname(__DIR__, 3);
        $mysql = file_get_contents($root . '/migrations/mysql/Version45200.php');
        $sqlite = file_get_contents($root . '/migrations/sqlite/Version45200.php');
        self::assertIsString($mysql);
        self::assertIsString($sqlite);
        foreach (['sharepoint_document_provenance','sharepoint_import_job','UNIQ_SP_PROVENANCE_VERSION','UNIQ_SP_IMPORT_IDEMPOTENCY','IDX_SP_IMPORT_RETRY','source_untrusted','idempotency_key','next_attempt_at'] as $needle) {
            self::assertStringContainsString($needle, $mysql);
            self::assertStringContainsString($needle, $sqlite);
        }
    }
}
