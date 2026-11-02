<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;

/**
 * US-071: the environment selects the storage, and an unusable object
 * storage configuration stops the startup.
 */
final class ObjectStorageConfigurationTest extends TestCase
{
    public function testLocalDiskIsTheDefaultAndNeedsNothing(): void
    {
        $configuration = new ObjectStorageConfiguration([]);

        $configuration->assertUsable('prod');

        self::assertFalse($configuration->usesObjectStorage());
        self::assertSame(ObjectStorageConfiguration::DEFAULT_TTL, $configuration->signedUrlTtl);
    }

    public function testCompleteObjectStorageIsAccepted(): void
    {
        $configuration = new ObjectStorageConfiguration($this->storage());

        $configuration->assertUsable('prod');

        self::assertTrue($configuration->usesObjectStorage());
        self::assertSame('https://s3.example.test', $configuration->endpoint);
        self::assertSame('https://s3.example.test', $configuration->browserEndpoint());
    }

    public function testBrowserEndpointMayDifferFromTheInternalOne(): void
    {
        $configuration = new ObjectStorageConfiguration(
            $this->storage(['public_endpoint' => 'https://files.example.test/']),
        );

        self::assertSame('https://files.example.test', $configuration->browserEndpoint());
    }

    /** @dataProvider unusableConfigurations */
    public function testUnusableConfigurationStopsStartup(array $values, string $environment, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        (new ObjectStorageConfiguration($values))->assertUsable($environment);
    }

    /** C2-06: outside production the storage may encrypt by default; in production the application must ask. */
    public function testEncryptionMayBeLeftToTheProviderOutsideProductionOnly(): void
    {
        $configuration = new ObjectStorageConfiguration($this->storage(['server_side_encryption' => '']));

        $configuration->assertUsable('test');
        self::assertSame('', $configuration->serverSideEncryption);

        foreach (['AES256', 'aws:kms'] as $algorithm) {
            (new ObjectStorageConfiguration($this->storage(['server_side_encryption' => $algorithm])))
                ->assertUsable('prod');
        }
    }

    public function testHttpEndpointIsAcceptedOutsideProduction(): void
    {
        $configuration = new ObjectStorageConfiguration($this->storage(['endpoint' => 'http://storage:8333']));

        $configuration->assertUsable('test');

        self::assertTrue($configuration->usesObjectStorage());
    }

    public function testHttpEndpointInProductionNeedsAnExplicitDecision(): void
    {
        $configuration = new ObjectStorageConfiguration($this->storage([
            'endpoint' => 'http://storage:8333',
            'insecure_endpoint_allowed' => true,
        ]));

        $configuration->assertUsable('prod');

        self::assertTrue($configuration->insecureEndpoint);
    }

    public function testSecretIsNotExposedWhenTheObjectIsDumped(): void
    {
        $configuration = new ObjectStorageConfiguration($this->storage());

        self::assertSame('secret-value-0123456789', $configuration->secretAccessKey());
        self::assertStringNotContainsString(
            'secret-value-0123456789',
            (string) json_encode(get_object_vars($configuration)),
        );
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function unusableConfigurations(): iterable
    {
        yield 'unknown driver' => [['driver' => 'ftp'], 'dev', 'STORAGE_DRIVER must be "local" or "s3"'];
        yield 'no bucket' => [self::storage(['bucket' => '']), 'dev', 'requires S3_BUCKET'];
        yield 'no region' => [self::storage(['region' => ' ']), 'dev', 'requires S3_REGION'];
        yield 'no credentials' => [
            self::storage(['access_key_id' => '', 'secret_access_key' => '']),
            'dev',
            'requires S3_ACCESS_KEY_ID, S3_SECRET_ACCESS_KEY',
        ];
        yield 'validity too short' => [self::storage(['signed_url_ttl' => 5]), 'dev', 'S3_SIGNED_URL_TTL'];
        // C2-06: encryption at rest is mandatory in production.
        yield 'no encryption in production' => [
            self::storage(['server_side_encryption' => '']),
            'prod',
            'S3_SERVER_SIDE_ENCRYPTION must be "AES256" or "aws:kms" when ENVIRONMENT=prod',
        ];
        yield 'no encryption in production, spaces only' => [
            self::storage(['server_side_encryption' => '  ']),
            'PROD',
            'S3_SERVER_SIDE_ENCRYPTION must be "AES256" or "aws:kms" when ENVIRONMENT=prod',
        ];
        yield 'validity too long' => [self::storage(['signed_url_ttl' => 86400]), 'dev', 'S3_SIGNED_URL_TTL'];
        yield 'unknown encryption' => [
            self::storage(['server_side_encryption' => 'rot13']),
            'dev',
            'S3_SERVER_SIDE_ENCRYPTION',
        ];
        yield 'http endpoint in production' => [
            self::storage(['endpoint' => 'http://storage:8333']),
            'prod',
            'S3_ENDPOINT must use https',
        ];
        yield 'http browser endpoint in production' => [
            self::storage(['public_endpoint' => 'http://files.example.test']),
            ' PROD ',
            'S3_PUBLIC_ENDPOINT must use https',
        ];
    }

    /**
     * @param array<string, mixed> $bucket
     * @return array<string, mixed>
     */
    private static function storage(array $bucket = []): array
    {
        return [
            'driver' => 'S3',
            's3' => $bucket + [
                'bucket' => 'avatawork',
                'region' => 'fr-par',
                'endpoint' => 'https://s3.example.test/',
                'public_endpoint' => '',
                'access_key_id' => 'access-key',
                'secret_access_key' => 'secret-value-0123456789',
                'path_style' => true,
                'server_side_encryption' => 'AES256',
                'signed_url_ttl' => 300,
            ],
        ];
    }
}
