<?php

declare(strict_types=1);

namespace Tests\Integration\S3;

use Aws\S3\Exception\S3Exception;
use Shared\Infrastructure\Backup\BackupVault;
use Shared\Infrastructure\FileSystem\ObjectStorage\BucketInspector;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Shared\Infrastructure\FileSystem\ObjectStorage\S3ClientFactory;

/**
 * US-081: a backup stored off site comes back byte for byte, from a bucket
 * that is not the one of the application.
 */
final class BackupVaultTest extends ObjectStorageTestCase
{
    /** Backup set of the tests: a date no real backup can have. */
    private const SET = '19990101T000000Z';

    protected function tearDown(): void
    {
        $vault = $this->vaultConfiguration();
        $client = (new S3ClientFactory())->internal($vault);
        $objects = $client->listObjectsV2(['Bucket' => $vault->bucket, 'Prefix' => self::SET . '/']);
        foreach ($objects['Contents'] ?? [] as $object) {
            $client->deleteObject(['Bucket' => $vault->bucket, 'Key' => (string) $object['Key']]);
        }

        parent::tearDown();
    }

    public function testBackupComesBackByteForByte(): void
    {
        // Larger than the memory buffer of the vault: the temporary file is used.
        $contents = str_repeat(hash('sha512', 'avatawork-backup', true), 150_000);
        $name = self::SET . '/database.sql.gz.gpg';

        $stored = $this->vault()->store($name, $this->stream($contents));

        self::assertSame(strlen($contents), $stored);
        self::assertGreaterThan(8 * 1024 * 1024, $stored);

        $target = fopen('php://temp', 'w+b');
        self::assertIsResource($target);
        $fetched = $this->vault()->fetch($name, $target);
        rewind($target);

        self::assertSame($stored, $fetched);
        self::assertSame(hash('sha256', $contents), hash('sha256', (string) stream_get_contents($target)));
        fclose($target);
    }

    public function testBackupIsReadFromAPipe(): void
    {
        // The backup script sends the file on the standard input, which
        // cannot be rewound nor measured.
        $contents = str_repeat("manifest line\n", 2_000);
        [$reader, $writer] = $this->pipe();
        fwrite($writer, $contents);
        fclose($writer);

        $stored = $this->vault()->store(self::SET . '/manifest.json', $reader);
        fclose($reader);

        self::assertSame(strlen($contents), $stored);
    }

    public function testStoredBackupsAreListedWithTheirSize(): void
    {
        $this->vault()->store(self::SET . '/SHA256SUMS', $this->stream('checksums'));
        $this->vault()->store(self::SET . '/manifest.json', $this->stream('{"format": 1}'));

        $listed = array_filter(
            $this->vault()->list(),
            static fn (string $name): bool => str_starts_with($name, self::SET . '/'),
            ARRAY_FILTER_USE_KEY,
        );

        self::assertSame(
            [self::SET . '/SHA256SUMS' => 9, self::SET . '/manifest.json' => 13],
            $listed,
        );
    }

    public function testBackupIsEncryptedAtRestAndKeptOutOfTheApplicationBucket(): void
    {
        $name = self::SET . '/files.tar.gz.gpg';
        $this->vault()->store($name, $this->stream('archive'));
        $vault = $this->vaultConfiguration();

        $head = $this->client()->headObject(['Bucket' => $vault->bucket, 'Key' => $name]);
        self::assertSame('AES256', (string) $head['ServerSideEncryption']);

        self::assertNotSame($this->configuration()->bucket, $vault->bucket);
        $this->expectException(S3Exception::class);
        $this->client()->headObject(['Bucket' => $this->configuration()->bucket, 'Key' => $name]);
    }

    public function testMissingBackupIsAnError(): void
    {
        $target = fopen('php://temp', 'w+b');
        self::assertIsResource($target);

        $this->expectException(S3Exception::class);

        try {
            $this->vault()->fetch(self::SET . '/absent.gpg', $target);
        } finally {
            fclose($target);
        }
    }

    private function vault(): BackupVault
    {
        $configuration = $this->vaultConfiguration();
        (new BucketInspector($configuration, new S3ClientFactory()))->createBucket();

        return new BackupVault($configuration, new S3ClientFactory(), 'test');
    }

    /** Same server as the suite, another bucket: what BACKUP_S3_* describe. */
    private function vaultConfiguration(): ObjectStorageConfiguration
    {
        $application = $this->configuration();

        return new ObjectStorageConfiguration([
            'driver' => ObjectStorageConfiguration::DRIVER_S3,
            's3' => [
                'bucket' => $application->bucket . '-backups',
                'region' => $application->region,
                'endpoint' => $application->endpoint,
                'access_key_id' => $application->accessKeyId,
                'secret_access_key' => $application->secretAccessKey(),
                'path_style' => $application->pathStyle,
                'server_side_encryption' => 'AES256',
            ],
        ]);
    }

    /** @return resource */
    private function stream(string $contents)
    {
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }

    /** @return array{resource, resource} Reading end and writing end. */
    private function pipe(): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);

        return [$pair[0], $pair[1]];
    }
}
