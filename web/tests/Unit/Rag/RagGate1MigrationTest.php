<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use PHPUnit\Framework\TestCase;

final class RagGate1MigrationTest extends TestCase
{
    public function testMysqlAndSqliteMigrationsRemainEquivalentAndSecretFree(): void
    {
        $root = dirname(__DIR__, 3);
        $mysql = (string) file_get_contents($root . '/migrations/mysql/Version45400.php');
        $sqlite = (string) file_get_contents($root . '/migrations/sqlite/Version45400.php');

        foreach (
            [
                'rag_workspace_connection',
                'rag_assistant_binding',
                'rag_remote_document',
                'rag_remote_operation',
                'rag_usage_metric',
                'workspace_id',
                'provider_file_id',
                'acl_version',
                'circuit_state',
                'idempotency_key',
            ] as $name
        ) {
            self::assertStringContainsString($name, $mysql);
            self::assertStringContainsString($name, $sqlite);
        }

        self::assertStringNotContainsString('api_key', strtolower($mysql));
        self::assertStringNotContainsString('api_key', strtolower($sqlite));
    }

    public function testWorkspaceDeletionCascadesAllLocalManagedRagStateInBothDialects(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['mysql', 'sqlite'] as $dialect) {
            $migration = (string) file_get_contents(
                $root . '/migrations/' . $dialect . '/Version45400.php',
            );
            foreach (
                [
                    'FK_RAG_CONNECTION_WORKSPACE',
                    'FK_RAG_ASSISTANT_WORKSPACE',
                    'FK_RAG_DOCUMENT_WORKSPACE',
                    'FK_RAG_OPERATION_WORKSPACE',
                    'FK_RAG_USAGE_WORKSPACE',
                ] as $constraint
            ) {
                self::assertMatchesRegularExpression(
                    '/' . $constraint . '.{1,180}ON DELETE CASCADE/s',
                    $migration,
                    $dialect . ' must cascade ' . $constraint,
                );
            }
        }
    }
}
