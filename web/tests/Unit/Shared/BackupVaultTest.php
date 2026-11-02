<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\Backup\BackupVault;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Shared\Infrastructure\FileSystem\ObjectStorage\S3ClientFactory;

/**
 * US-081: the off-site bucket of the backups is reached with a complete and
 * encrypted configuration only, and nothing but a backup can be named.
 */
final class BackupVaultTest extends TestCase
{
    public function testNothingIsDoneWithoutABucket(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('BACKUP_S3_BUCKET');

        $this->vault(['driver' => 'local', 's3' => []], 'prod');
    }

    public function testIncompleteCredentialsAreNamed(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('BACKUP_S3_REGION, BACKUP_S3_SECRET_ACCESS_KEY');

        $this->vault($this->backup(['region' => '', 'secret_access_key' => '']), 'prod');
    }

    public function testClearTextEndpointIsRefusedInProduction(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('BACKUP_S3_ENDPOINT must use https in production');

        $this->vault($this->backup(['endpoint' => 'http://vault.example.test']), 'prod');
    }

    /** @dataProvider acceptedConfigurations */
    public function testUsableConfigurationIsAccepted(array $bucket, string $environment): void
    {
        self::assertInstanceOf(BackupVault::class, $this->vault($this->backup($bucket), $environment));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function acceptedConfigurations(): array
    {
        return [
            'https in production' => [[], 'prod'],
            'provider default endpoint' => [['endpoint' => ''], 'prod'],
            'http outside production' => [['endpoint' => 'http://storage:8333'], 'test'],
            'http in production, decided' => [
                ['endpoint' => 'http://storage:8333', 'insecure_endpoint_allowed' => true],
                'prod',
            ],
        ];
    }

    /** @dataProvider refusedNames */
    public function testOnlyABackupCanBeNamed(string $name): void
    {
        $vault = $this->vault($this->backup(), 'prod');
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);

        // The name is refused before anything is sent to the storage.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid backup name');

        try {
            $vault->store($name, $stream);
        } finally {
            fclose($stream);
        }
    }

    /** @dataProvider refusedNames */
    public function testOnlyABackupCanBeFetched(string $name): void
    {
        $vault = $this->vault($this->backup(), 'prod');
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);

        $this->expectException(InvalidArgumentException::class);

        try {
            $vault->fetch($name, $stream);
        } finally {
            fclose($stream);
        }
    }

    /** @return array<string, array{string}> */
    public static function refusedNames(): array
    {
        return [
            'empty' => [''],
            'no backup set' => ['database.sql.gz.gpg'],
            'parent directory' => ['20260929T181500Z/../database.sql.gz.gpg'],
            'hidden file' => ['20260929T181500Z/.env'],
            'nested directory' => ['20260929T181500Z/a/b'],
            'absolute path' => ['/20260929T181500Z/manifest.json'],
            'date without time' => ['20260929/manifest.json'],
            'trailing line' => ["20260929T181500Z/manifest.json\n"],
            'file of the application' => ['uploads/photo.png'],
        ];
    }

    /**
     * @param array<string, mixed> $bucket
     * @return array<string, mixed>
     */
    private function backup(array $bucket = []): array
    {
        return [
            'driver' => 's3',
            's3' => $bucket + [
                'bucket' => 'avatawork-backups',
                'region' => 'eu-west-3',
                'endpoint' => 'https://vault.example.test',
                'access_key_id' => 'test-only-access-key',
                'secret_access_key' => str_repeat('test-only-', 4),
                'path_style' => true,
                'server_side_encryption' => 'AES256',
            ],
        ];
    }

    /** @param array<string, mixed> $values */
    private function vault(array $values, string $environment): BackupVault
    {
        return new BackupVault(new ObjectStorageConfiguration($values), new S3ClientFactory(), $environment);
    }
}
