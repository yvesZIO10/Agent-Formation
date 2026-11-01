<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Infrastructure\Backup\MissionBackupBundle;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Shared\Infrastructure\FileSystem\PrivateStorage;
use PHPUnit\Framework\TestCase;
final class MissionBackupTest extends TestCase
{
    public function testMysqlDumpBundlePreservesSqlAndPrivateFiles(): void
    {
        $root = sys_get_temp_dir() . '/avatawork-mysql-backup-test-' . bin2hex(random_bytes(8)); mkdir($root, 0700);
        try {
            file_put_contents($root . '/dump.sql', "CREATE TABLE proof (id INT);\nINSERT INTO proof VALUES (1);\n");
            $storage = new PrivateStorage(new LocalFilesystemAdapter($root . '/private-source'));
            $storage->write('missions/proof.txt', 'preuve');
            $service = new MissionBackupBundle();
            $manifest = $service->createSqlDump($root . '/dump.sql', $storage, $root . '/bundle', true);
            self::assertSame('avatawork-mysql-private-v1', $manifest['format']);
            $restored = $service->restore($root . '/bundle', $root . '/restored');
            self::assertSame('database.sql', $restored['database_file']);
            self::assertSame(file_get_contents($root . '/dump.sql'), file_get_contents($root . '/restored/database.sql'));
            self::assertSame('preuve', file_get_contents($root . '/restored/private/missions/proof.txt'));
        } finally { \Tests\Support\TemporaryDirectory::remove($root); }
    }

    public function testJointRestoreKeepsDatabaseAndPrivateDeliverablesFromOneSnapshot(): void
    {
        $root = sys_get_temp_dir() . '/avatawork-backup-test-' . bin2hex(random_bytes(8)); mkdir($root, 0700);
        try {
            $db = new \PDO('sqlite:' . $root . '/source.sqlite');
            $db->exec("CREATE TABLE deliverable (path TEXT, version INT); INSERT INTO deliverable VALUES ('missions/result.txt', 1)");
            $storage = new PrivateStorage(new LocalFilesystemAdapter($root . '/source-files'));
            $storage->write('missions/result.txt', 'Version un');
            $service = new MissionBackupBundle(); $manifest = $service->create($root . '/source.sqlite', $storage, $root . '/bundle', true);
            $db->exec('UPDATE deliverable SET version = 2'); $storage->write('missions/result.txt', 'Version deux');
            $restored = $service->restore($root . '/bundle', $root . '/restored');
            $read = new \PDO('sqlite:' . $root . '/restored/database.sqlite');
            self::assertSame(1, (int) $read->query('SELECT version FROM deliverable')->fetchColumn());
            self::assertSame('Version un', file_get_contents($root . '/restored/private/missions/result.txt'));
            self::assertSame($manifest['database_sha256'], $restored['database_sha256']);
            $db = null; $read = null;
            file_put_contents($root . '/bundle/private/missions/result.txt', 'Corrompu');
            $this->expectExceptionMessage('backup_file_checksum_mismatch');
            $service->restore($root . '/bundle', $root . '/invalid-restore');
        } finally { $db = null; $read = null; \Tests\Support\TemporaryDirectory::remove($root); }
    }
}
