<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use PHPUnit\Framework\TestCase;

final class AccessMigrationCompatibilityTest extends TestCase
{
    public function testMysqlMigrationUsesMariaDbCompatibleUuidExpressions(): void
    {
        $migration = file_get_contents(
            dirname(__DIR__, 3) . '/migrations/mysql/Version44500.php',
        );

        self::assertIsString($migration);
        self::assertStringNotContainsString('UUID_TO_BIN(', $migration);
        self::assertStringNotContainsString('BIN_TO_UUID(', $migration);
        self::assertStringContainsString("UNHEX(REPLACE(UUID(), '-', ''))", $migration);
        self::assertStringContainsString('SUBSTRING(HEX(task.folder_id)', $migration);
    }
}
