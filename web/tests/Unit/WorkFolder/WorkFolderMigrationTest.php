<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use PDO;
use PHPUnit\Framework\TestCase;

final class WorkFolderMigrationTest extends TestCase
{
    public function testClientProfileMigrationUsesMysqlCompatibleColumnGuards(): void
    {
        $migration = file_get_contents(
            dirname(__DIR__, 3) . '/migrations/mysql/Version41400.php'
        ) ?: '';

        self::assertStringNotContainsString(
            'ADD COLUMN IF NOT EXISTS',
            $migration
        );
        self::assertStringContainsString(
            "hasColumn('client_website')",
            $migration
        );
        self::assertStringContainsString(
            "hasColumn('client_industry')",
            $migration
        );
        self::assertStringContainsString(
            "hasColumn('client_primary_need')",
            $migration
        );
    }

    public function testSystemFoldersMigrationSqlIsPresentForMysqlAndSqlite(): void
    {
        $root = dirname(__DIR__, 3);
        $mysql = file_get_contents($root . '/migrations/mysql/Version43100.php') ?: '';
        $sqlite = file_get_contents($root . '/migrations/sqlite/Version43100.php') ?: '';
        $sql = "UPDATE work_folder SET type = 'client' WHERE type = 'system'";

        self::assertStringContainsString($sql, $mysql);
        self::assertStringContainsString($sql, $sqlite);
    }

    public function testSystemFoldersMigrationKeepsExistingRelationsUntouched(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $pdo->exec('CREATE TABLE work_folder (id TEXT PRIMARY KEY, type TEXT NOT NULL, parent_id TEXT NULL)');
        $pdo->exec('CREATE TABLE work_folder_contact (id TEXT PRIMARY KEY, folder_id TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE work_folder_link (id TEXT PRIMARY KEY, folder_id TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE work_folder_item (id TEXT PRIMARY KEY, folder_id TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE work_folder_task (id TEXT PRIMARY KEY, folder_id TEXT NOT NULL)');
        $pdo->exec("INSERT INTO work_folder (id, type, parent_id) VALUES ('root-1', 'system', 'parent-keep'), ('project-1', 'project', 'root-1')");
        $pdo->exec("INSERT INTO work_folder_contact (id, folder_id) VALUES ('contact-1', 'root-1')");
        $pdo->exec("INSERT INTO work_folder_link (id, folder_id) VALUES ('link-1', 'root-1')");
        $pdo->exec("INSERT INTO work_folder_item (id, folder_id) VALUES ('item-1', 'root-1')");
        $pdo->exec("INSERT INTO work_folder_task (id, folder_id) VALUES ('task-1', 'project-1')");

        $pdo->exec("UPDATE work_folder SET type = 'client' WHERE type = 'system'");

        $root = $pdo->query("SELECT id, type, parent_id FROM work_folder WHERE id = 'root-1'")->fetch(PDO::FETCH_ASSOC);
        $project = $pdo->query("SELECT id, type, parent_id FROM work_folder WHERE id = 'project-1'")->fetch(PDO::FETCH_ASSOC);

        self::assertSame(['id' => 'root-1', 'type' => 'client', 'parent_id' => 'parent-keep'], $root);
        self::assertSame(['id' => 'project-1', 'type' => 'project', 'parent_id' => 'root-1'], $project);
        self::assertSame('root-1', $pdo->query("SELECT folder_id FROM work_folder_contact WHERE id = 'contact-1'")->fetchColumn());
        self::assertSame('root-1', $pdo->query("SELECT folder_id FROM work_folder_link WHERE id = 'link-1'")->fetchColumn());
        self::assertSame('root-1', $pdo->query("SELECT folder_id FROM work_folder_item WHERE id = 'item-1'")->fetchColumn());
        self::assertSame('project-1', $pdo->query("SELECT folder_id FROM work_folder_task WHERE id = 'task-1'")->fetchColumn());
    }
}
