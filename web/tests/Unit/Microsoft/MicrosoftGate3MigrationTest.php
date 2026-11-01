<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use PHPUnit\Framework\TestCase;

final class MicrosoftGate3MigrationTest extends TestCase
{
    public function testMySqlAndSqliteMigrationsContainEquivalentGateThreeTables(): void
    {
        $root = dirname(__DIR__, 3);
        $mysql = (string) file_get_contents($root . '/migrations/mysql/Version45100.php');
        $sqlite = (string) file_get_contents($root . '/migrations/sqlite/Version45100.php');
        foreach (
            [
            'sharepoint_site_connection',
            'sharepoint_drive_selection',
            'sharepoint_binding',
            'UNIQ_SP_SITE_WORKSPACE',
            'UNIQ_SP_DRIVE_SITE',
            'UNIQ_SP_BINDING_WORK_FOLDER',
            'work_folder_id',
            ] as $element
        ) {
            self::assertStringContainsString($element, $mysql);
            self::assertStringContainsString($element, $sqlite);
        }
    }
}
