<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use PHPUnit\Framework\TestCase;

final class MicrosoftGate2MigrationTest extends TestCase
{
    public function testMySqlAndSqliteMigrationsContainEquivalentGateTwoTables(): void
    {
        $root = dirname(__DIR__, 3);
        $mysql = file_get_contents($root . '/migrations/mysql/Version45000.php');
        $sqlite = file_get_contents($root . '/migrations/sqlite/Version45000.php');
        self::assertIsString($mysql);
        self::assertIsString($sqlite);
        foreach (
            [
            'microsoft_delegated_credential',
            'microsoft_token_secret',
            'microsoft_selected_grant',
            'microsoft_capability_control',
            'delegated_client_id',
            'service_client_id',
            'lock_version',
            ] as $schemaElement
        ) {
            self::assertStringContainsString($schemaElement, $mysql);
            self::assertStringContainsString($schemaElement, $sqlite);
        }
    }

    public function testManifestsContainOnlySelectedGraphPermissions(): void
    {
        $root = dirname(__DIR__, 3) . '/docs/microsoft-integration/entra/';
        foreach (glob($root . 'avatawork-sharepoint-*.json') ?: [] as $path) {
            $json = (string) file_get_contents($path);
            self::assertStringNotContainsString('Sites.ReadWrite.All', $json);
            self::assertStringNotContainsString('Files.ReadWrite.All', $json);
            self::assertStringContainsString('Sites.Selected', $json);
            json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        }
    }
}
