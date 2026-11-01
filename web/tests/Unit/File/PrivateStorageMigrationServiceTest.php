<?php

declare(strict_types=1);

namespace Tests\Unit\File;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use File\Infrastructure\PrivateStorageMigrationService;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\PrivateEmbeddingStorage;
use Shared\Infrastructure\FileSystem\PrivateStorage;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class PrivateStorageMigrationServiceTest extends TestCase
{
    private string $directory;
    private Connection $connection;
    private TestCdn $cdn;
    private PrivateStorage $uploads;
    private PrivateEmbeddingStorage $embeddings;
    private PrivateStorageMigrationService $service;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/avata-private-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/cdn', 0700, true);
        mkdir($this->directory . '/uploads', 0700, true);
        mkdir($this->directory . '/embeddings', 0700, true);

        $this->cdn = new TestCdn(new LocalFilesystemAdapter(
            $this->directory . '/cdn'
        ));
        $this->uploads = new PrivateStorage(new LocalFilesystemAdapter(
            $this->directory . '/uploads'
        ));
        $this->embeddings = new PrivateEmbeddingStorage(new LocalFilesystemAdapter(
            $this->directory . '/embeddings'
        ));
        $this->service = new PrivateStorageMigrationService(
            $this->cdn,
            $this->uploads,
            $this->embeddings,
        );

        $this->connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $this->createSchema();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        $this->removeDirectory($this->directory);
    }

    public function testMovesVerifiedUploadThenUpdatesDatabaseAndDeletesPublicCopy(): void
    {
        $id = random_bytes(16);
        $this->cdn->write('legacy/source.txt', 'private source');
        $this->insertFile($id, 'legacy/source.txt', strlen('private source'));
        $this->connection->insert('data_unit', [
            'id' => random_bytes(16),
            'file_id' => $id,
        ], [
            'id' => ParameterType::BINARY,
            'file_id' => ParameterType::BINARY,
        ]);

        $result = $this->service->migrateUploads($this->connection);

        self::assertSame(1, $result['migrated']);
        self::assertSame(0, $result['failed']);
        $row = $this->connection->fetchAssociative(
            'SELECT storage, object_key, url FROM file WHERE id = ?',
            [$id],
            [ParameterType::BINARY],
        );
        self::assertSame('private', $row['storage']);
        self::assertNull($row['url']);
        self::assertSame(
            'private source',
            $this->uploads->read((string) $row['object_key']),
        );
        self::assertFalse($this->cdn->fileExists('legacy/source.txt'));
    }

    public function testDryRunDoesNotWriteUpdateOrDelete(): void
    {
        $id = random_bytes(16);
        $this->cdn->write('legacy/source.txt', 'dry run');
        $this->insertFile($id, 'legacy/source.txt', strlen('dry run'));
        $this->connection->insert('data_unit', [
            'id' => random_bytes(16),
            'file_id' => $id,
        ], [
            'id' => ParameterType::BINARY,
            'file_id' => ParameterType::BINARY,
        ]);

        $result = $this->service->migrateUploads(
            $this->connection,
            dryRun: true,
        );

        self::assertSame(1, $result['migrated']);
        self::assertSame(
            'local',
            $this->connection->fetchOne(
                'SELECT storage FROM file WHERE id = ?',
                [$id],
                [ParameterType::BINARY],
            ),
        );
        self::assertTrue($this->cdn->fileExists('legacy/source.txt'));
        self::assertSame([], iterator_to_array($this->uploads->listContents('', true)));
    }

    public function testLeavesDatabaseUntouchedWhenPrivateChecksumCannotBeVerified(): void
    {
        $id = random_bytes(16);
        $idHex = bin2hex($id);
        $this->cdn->write('legacy/source.txt', 'expected');
        $this->uploads->write('migrated/' . $idHex . '.txt', 'corrupt');
        $this->insertFile($id, 'legacy/source.txt', strlen('expected'));
        $this->connection->insert('data_unit', [
            'id' => random_bytes(16),
            'file_id' => $id,
        ], [
            'id' => ParameterType::BINARY,
            'file_id' => ParameterType::BINARY,
        ]);

        $result = $this->service->migrateUploads($this->connection);

        self::assertSame(1, $result['failed']);
        self::assertSame(
            'local',
            $this->connection->fetchOne(
                'SELECT storage FROM file WHERE id = ?',
                [$id],
                [ParameterType::BINARY],
            ),
        );
        self::assertTrue($this->cdn->fileExists('legacy/source.txt'));
    }

    public function testMovesLegacyEmbeddingWithChecksumAndSupportsResume(): void
    {
        $this->cdn->write('embeddings/abc.json', '{"safe":true}');

        $result = $this->service->migrateEmbeddings();

        self::assertSame(1, $result['migrated']);
        self::assertSame('{"safe":true}', $this->embeddings->read('abc.json'));
        self::assertFalse($this->cdn->fileExists('embeddings/abc.json'));

        $second = $this->service->migrateEmbeddings();
        self::assertSame(0, $second['migrated']);
        self::assertSame(0, $second['failed']);
    }

    /**
     * US-027: the batch size is clamped, so the LIMIT is always a bounded
     * integer, whatever the caller passes.
     *
     * @dataProvider batchSizes
     */
    public function testBatchSizeIsBoundedAndTheLimitIsBound(int $batchSize, int $processed, bool $remaining): void
    {
        foreach (['a', 'b', 'c'] as $suffix) {
            $id = random_bytes(16);
            $this->cdn->write('legacy/' . $suffix . '.txt', 'content ' . $suffix);
            $this->insertFile($id, 'legacy/' . $suffix . '.txt', strlen('content ' . $suffix));
            $this->connection->insert('data_unit', [
                'id' => random_bytes(16),
                'file_id' => $id,
            ], ['id' => ParameterType::BINARY, 'file_id' => ParameterType::BINARY]);
        }

        $result = $this->service->migrateUploads($this->connection, batchSize: $batchSize);

        self::assertSame($processed, $result['migrated'] + $result['failed']);
        self::assertSame($remaining, $result['remaining']);
    }

    /**
     * @return iterable<string, array{int, int, bool}>
     */
    public static function batchSizes(): iterable
    {
        yield 'normal' => [2, 2, true];
        yield 'zero is clamped to one' => [0, 1, true];
        yield 'negative is clamped to one' => [-5, 1, true];
        yield 'huge is clamped to the maximum' => [PHP_INT_MAX, 3, false];
    }

    public function testHostileCursorIsBoundNotInterpolated(): void
    {
        $id = random_bytes(16);
        $this->cdn->write('legacy/only.txt', 'only');
        $this->insertFile($id, 'legacy/only.txt', 4);
        $this->connection->insert('data_unit', [
            'id' => random_bytes(16),
            'file_id' => $id,
        ], ['id' => ParameterType::BINARY, 'file_id' => ParameterType::BINARY]);

        $result = $this->service->migrateUploads(
            $this->connection,
            afterId: "' OR 1=1 UNION SELECT NULL,NULL,NULL,NULL -- ",
        );

        self::assertIsInt($result['migrated']);
        self::assertSame(
            1,
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM file'),
            'nothing was altered by the cursor',
        );
    }

    private function insertFile(string $id, string $key, int $size): void
    {
        $this->connection->insert('file', [
            'id' => $id,
            'storage' => 'local',
            'object_key' => $key,
            'url' => 'https://public.example/' . $key,
            'size' => $size,
        ], [
            'id' => ParameterType::BINARY,
        ]);
    }

    private function createSchema(): void
    {
        foreach (
            [
            'CREATE TABLE file (id BLOB PRIMARY KEY, storage TEXT NOT NULL, object_key TEXT NOT NULL, url TEXT NULL, size INTEGER NOT NULL)',
            'CREATE TABLE data_unit (id BLOB PRIMARY KEY, file_id BLOB NULL)',
            'CREATE TABLE message_file (message_id BLOB NOT NULL, file_id BLOB NOT NULL)',
            'CREATE TABLE message (id BLOB PRIMARY KEY, speech_file_id BLOB NULL)',
            'CREATE TABLE import_job (id BLOB PRIMARY KEY, file_id BLOB NOT NULL)',
            'CREATE TABLE library_item (id BLOB PRIMARY KEY, input_file_id BLOB NULL)',
            ] as $sql
        ) {
            $this->connection->executeStatement($sql);
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(
                $directory,
                \FilesystemIterator::SKIP_DOTS,
            ),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($directory);
    }
}

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses
final class TestCdn extends Filesystem implements CdnInterface
{
    public function getUrl(string $path): ?string
    {
        return 'https://public.example/' . ltrim($path, '/');
    }

    public function getAdapterLookupKey(): string
    {
        return 'local';
    }

    public function generatePath(
        string $ext,
        ?WorkspaceEntity $workspace = null,
        ?UserEntity $user = null,
    ): string {
        return 'generated.' . trim($ext, '.');
    }
}
