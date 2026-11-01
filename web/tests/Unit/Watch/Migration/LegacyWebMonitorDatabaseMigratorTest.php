<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Migration;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Watch\Application\Migration\LegacyWebMonitorDatabaseMigrator;

final class LegacyWebMonitorDatabaseMigratorTest extends TestCase
{
    public function testRepresentativeRowsAreMigratedOnceWithoutDeletingLegacyData(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->schema($db);
        $workspace = Uuid::uuid7()->getBytes();
        $user = Uuid::uuid7()->getBytes();
        $folder = Uuid::uuid7()->getBytes();
        $db->insert('work_folder', [
            'id' => $folder, 'workspace_id' => $workspace, 'owner_user_id' => $user, 'parent_id' => null,
            'type' => 'project', 'name' => 'Existant', 'summary' => null, 'client_website' => null,
            'client_industry' => null, 'client_primary_need' => null, 'status' => 'active',
            'created_at' => '2026-07-01 00:00:00', 'updated_at' => null,
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
            'owner_user_id' => ParameterType::BINARY,
        ]);
        $this->legacy($db, Uuid::uuid7()->getBytes(), $workspace, $user, $folder, 'active', null);
        $failedId = Uuid::uuid7()->getBytes();
        $this->legacy($db, $failedId, $workspace, $user, null, 'failed', 'Timeout fournisseur');

        $migrator = new LegacyWebMonitorDatabaseMigrator();
        self::assertSame(2, $migrator->migrate($db));
        self::assertSame(0, $migrator->migrate($db));
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM web_monitor'));
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM watch'));
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM watch_source'));
        self::assertSame(0, (int) $db->fetchOne('SELECT SUM(is_primary) FROM watch_source'));
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM work_folder'));

        $failed = $db->fetchAssociative(
            'SELECT status, health, consecutive_failures, last_error_message, folder_id'
            . ' FROM watch WHERE legacy_web_monitor_id = ?',
            [$failedId],
            [ParameterType::BINARY],
        );
        self::assertIsArray($failed);
        self::assertSame('active', $failed['status']);
        self::assertSame('error', $failed['health']);
        self::assertSame(3, (int) $failed['consecutive_failures']);
        self::assertSame('Timeout fournisseur', $failed['last_error_message']);
        self::assertNotNull($failed['folder_id']);
    }

    private function legacy(
        $db,
        string $id,
        string $workspace,
        string $user,
        ?string $folder,
        string $status,
        ?string $error,
    ): void {
        $db->insert('web_monitor', [
            'id' => $id, 'workspace_id' => $workspace, 'user_id' => $user, 'folder_id' => $folder,
            'url' => 'https://example.com/' . $status, 'title' => ucfirst($status), 'frequency_minutes' => 60,
            'status' => $status, 'last_hash' => hash('sha256', $status), 'last_summary' => 'resume',
            'last_checked_at' => '2026-07-22 08:00:00', 'next_check_at' => '2026-07-22 09:00:00',
            'created_at' => '2026-07-01 08:00:00', 'updated_at' => '2026-07-22 08:00:00',
            'metadata' => json_encode(['last_error' => $error], JSON_THROW_ON_ERROR),
        ], [
            'id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY,
            'user_id' => ParameterType::BINARY, 'folder_id' => ParameterType::BINARY,
        ]);
    }

    private function schema($db): void
    {
        $db->executeStatement(
            'CREATE TABLE work_folder (id BLOB PRIMARY KEY, workspace_id BLOB NOT NULL, owner_user_id BLOB,'
            . ' parent_id BLOB, type TEXT, name TEXT, summary TEXT, client_website TEXT, client_industry TEXT,'
            . ' client_primary_need TEXT, status TEXT, created_at TEXT, updated_at TEXT)'
        );
        $db->executeStatement(
            'CREATE TABLE web_monitor (id BLOB PRIMARY KEY, workspace_id BLOB NOT NULL, user_id BLOB NOT NULL,'
            . ' folder_id BLOB, url TEXT, title TEXT, frequency_minutes INTEGER, status TEXT, last_hash TEXT,'
            . ' last_summary TEXT, last_checked_at TEXT, next_check_at TEXT, created_at TEXT, updated_at TEXT,'
            . ' metadata JSON)'
        );
        $db->executeStatement(
            'CREATE TABLE watch (id BLOB PRIMARY KEY, workspace_id BLOB, folder_id BLOB, owner_user_id BLOB,'
            . ' legacy_web_monitor_id BLOB UNIQUE, name TEXT, mode TEXT, topic TEXT, frequency_minutes INTEGER,'
            . ' status TEXT, health TEXT, min_confidence REAL, min_novelty REAL, notify_urgent INTEGER,'
            . ' digest_enabled INTEGER, digest_time TEXT, timezone TEXT, next_run_at TEXT, last_run_at TEXT,'
            . ' next_digest_at TEXT, last_error_code TEXT, last_error_message TEXT, consecutive_failures INTEGER,'
            . ' config JSON, lock_version INTEGER, created_at TEXT, updated_at TEXT, archived_at TEXT)'
        );
        $db->executeStatement(
            'CREATE TABLE watch_source (id BLOB PRIMARY KEY, watch_id BLOB, kind TEXT, value TEXT,'
            . ' canonical_key TEXT, reliability REAL, is_primary INTEGER, state TEXT, last_hash TEXT,'
            . ' last_fetched_at TEXT, etag TEXT, last_modified TEXT, metadata JSON, created_at TEXT,'
            . ' updated_at TEXT)'
        );
    }
}
