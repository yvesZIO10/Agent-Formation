<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Storage;

use Aws\Command;
use Aws\S3\S3ClientInterface;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Watch\Infrastructure\Storage\FlysystemEvidenceStorage;
use Watch\Infrastructure\Storage\WatchEvidenceStorageFactory;

final class WatchEvidenceStorageFactoryTest extends TestCase
{
    public function testLocalDriverKeepsEvidencePrivateAndNamespaced(): void
    {
        $storage = $this->createMock(PrivateStorageInterface::class);
        $storage->expects(self::once())
            ->method('write')
            ->with(
                'watch-evidence/tenant/run/document.json',
                '{}',
                self::callback(static fn (array $options): bool => ($options['visibility'] ?? null) === 'private'),
            );

        $evidence = (new WatchEvidenceStorageFactory($storage))->create(['driver' => 'local']);
        $evidence->put('tenant/run/document.json', '{}');
    }

    public function testS3DriverCanBeBuiltWithoutPerformingNetworkIo(): void
    {
        $evidence = (new WatchEvidenceStorageFactory($this->createMock(PrivateStorageInterface::class)))->create([
            'driver' => 's3',
            'bucket' => 'avatawork-watch-staging',
            'region' => 'eu-west-1',
            'prefix' => 'watch-evidence/staging',
            'access_key_id' => 'test-access-key',
            'secret_access_key' => 'test-secret-key',
            'server_side_encryption' => 'AES256',
        ]);

        self::assertInstanceOf(FlysystemEvidenceStorage::class, $evidence);
    }

    public function testS3WriteUsesPrefixAndEncryptionWithoutSendingAnObjectAcl(): void
    {
        $client = $this->createMock(S3ClientInterface::class);
        $client->expects(self::once())
            ->method('upload')
            ->with(
                'avatawork-watch-staging',
                'watch-evidence/staging/tenant/proof.json',
                '{}',
                'private',
                self::callback(static function (array $options): bool {
                    if (($options['params']['ServerSideEncryption'] ?? null) !== 'AES256') {
                        return false;
                    }
                    $beforeUpload = $options['before_upload'] ?? null;
                    if (!is_callable($beforeUpload)) {
                        return false;
                    }
                    $command = new Command('PutObject', ['ACL' => 'private']);
                    $beforeUpload($command);
                    return !isset($command['ACL']);
                }),
            );

        $evidence = (new WatchEvidenceStorageFactory(
            $this->createMock(PrivateStorageInterface::class),
            $client,
        ))->create([
            'driver' => 's3',
            'bucket' => 'avatawork-watch-staging',
            'region' => 'eu-west-1',
            'prefix' => 'watch-evidence/staging',
            'server_side_encryption' => 'AES256',
        ]);

        $evidence->put('tenant/proof.json', '{}');
    }

    /** @dataProvider invalidConfigurations */
    public function testS3ConfigurationFailsClosed(array $configuration, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        (new WatchEvidenceStorageFactory($this->createMock(PrivateStorageInterface::class)))->create(
            array_merge([
                'driver' => 's3',
                'bucket' => 'avatawork-watch-staging',
                'region' => 'eu-west-1',
                'prefix' => 'watch-evidence/staging',
                'access_key_id' => 'test-access-key',
                'secret_access_key' => 'test-secret-key',
                'server_side_encryption' => 'AES256',
            ], $configuration),
        );
    }

    public function invalidConfigurations(): iterable
    {
        yield 'missing bucket' => [['bucket' => ''], 'WATCH_S3_BUCKET'];
        yield 'path traversal' => [['prefix' => '../private'], 'WATCH_S3_PREFIX'];
        yield 'insecure endpoint' => [['endpoint' => 'http://s3.example.test'], 'HTTPS origin'];
        yield 'endpoint credentials' => [['endpoint' => 'https://user:pass@s3.example.test'], 'HTTPS origin'];
        yield 'endpoint path' => [['endpoint' => 'https://s3.example.test/private'], 'HTTPS origin'];
        yield 'kms without key' => [['server_side_encryption' => 'aws:kms'], 'WATCH_S3_KMS_KEY_ID'];
        yield 'partial credentials' => [['secret_access_key' => ''], 'configured together'];
        yield 'no credentials' => [['access_key_id' => '', 'secret_access_key' => ''], 'credentials'];
    }

    public function testIamRoleIsAnExplicitCredentialStrategy(): void
    {
        $evidence = (new WatchEvidenceStorageFactory($this->createMock(PrivateStorageInterface::class)))->create([
            'driver' => 's3',
            'bucket' => 'avatawork-watch-staging',
            'region' => 'eu-west-1',
            'prefix' => 'watch-evidence/staging',
            'use_iam_role' => true,
            'server_side_encryption' => 'aws:kms',
            'kms_key_id' => 'alias/avatawork-watch-staging',
        ]);

        self::assertInstanceOf(FlysystemEvidenceStorage::class, $evidence);
    }
}
