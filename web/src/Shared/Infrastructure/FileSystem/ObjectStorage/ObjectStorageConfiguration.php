<?php

declare(strict_types=1);

namespace Shared\Infrastructure\FileSystem\ObjectStorage;

use RuntimeException;
use SensitiveParameter;

/**
 * Where user files are stored (US-071): on the local disk, or in a private
 * S3-compatible bucket. Built from the STORAGE_DRIVER and S3_* variables.
 */
final class ObjectStorageConfiguration
{
    public const DRIVER_LOCAL = 'local';
    public const DRIVER_S3 = 's3';

    public const DEFAULT_TTL = 300;
    public const MIN_TTL = 30;
    public const MAX_TTL = 3600;

    /** Prefixes of the three storage areas inside the bucket. */
    public const PREFIX_UPLOADS = 'uploads';
    public const PREFIX_PRIVATE_UPLOADS = 'private/uploads';
    public const PREFIX_PRIVATE_EMBEDDINGS = 'private/embeddings';

    private const ENCRYPTIONS = ['', 'AES256', 'aws:kms'];

    public readonly string $driver;
    public readonly string $bucket;
    public readonly string $region;
    public readonly string $endpoint;
    public readonly string $publicEndpoint;
    public readonly string $accessKeyId;
    public readonly bool $pathStyle;
    public readonly string $serverSideEncryption;
    public readonly int $signedUrlTtl;
    public readonly bool $insecureEndpoint;

    private string $secretAccessKey;

    /** @param array<string, mixed> $values The "config.storage" array. */
    public function __construct(
        #[SensitiveParameter]
        array $values,
    ) {
        $bucket = is_array($values['s3'] ?? null) ? $values['s3'] : [];

        $this->driver = strtolower(trim((string) ($values['driver'] ?? self::DRIVER_LOCAL)));
        $this->bucket = trim((string) ($bucket['bucket'] ?? ''));
        $this->region = trim((string) ($bucket['region'] ?? ''));
        $this->endpoint = rtrim(trim((string) ($bucket['endpoint'] ?? '')), '/');
        $this->publicEndpoint = rtrim(trim((string) ($bucket['public_endpoint'] ?? '')), '/');
        $this->accessKeyId = trim((string) ($bucket['access_key_id'] ?? ''));
        $this->secretAccessKey = (string) ($bucket['secret_access_key'] ?? '');
        $this->pathStyle = (bool) ($bucket['path_style'] ?? false);
        $this->serverSideEncryption = trim((string) ($bucket['server_side_encryption'] ?? ''));
        $this->signedUrlTtl = (int) ($bucket['signed_url_ttl'] ?? self::DEFAULT_TTL);
        $this->insecureEndpoint = (bool) ($bucket['insecure_endpoint_allowed'] ?? false);
    }

    public function usesObjectStorage(): bool
    {
        return $this->driver === self::DRIVER_S3;
    }

    public function secretAccessKey(): string
    {
        return $this->secretAccessKey;
    }

    /** Endpoint a browser can reach; the internal endpoint when none is set. */
    public function browserEndpoint(): string
    {
        return $this->publicEndpoint !== '' ? $this->publicEndpoint : $this->endpoint;
    }

    /**
     * Refuses an unusable configuration at startup, rather than at the first
     * upload.
     */
    public function assertUsable(string $environment): void
    {
        if (!in_array($this->driver, [self::DRIVER_LOCAL, self::DRIVER_S3], true)) {
            throw new RuntimeException('Unsafe storage configuration: STORAGE_DRIVER must be "local" or "s3".');
        }

        if (!$this->usesObjectStorage()) {
            return;
        }

        $this->assertComplete();
        $this->assertBounded();

        if (strtolower(trim($environment)) !== 'prod') {
            return;
        }

        if (!$this->insecureEndpoint) {
            $this->assertEncryptedTransport($this->endpoint, 'S3_ENDPOINT');
            $this->assertEncryptedTransport($this->publicEndpoint, 'S3_PUBLIC_ENDPOINT');
        }

        // Encryption at rest is not optional in production (C2-06): the
        // application asks the storage for it on every write.
        if ($this->serverSideEncryption === '') {
            throw new RuntimeException(
                'Unsafe production configuration: S3_SERVER_SIDE_ENCRYPTION must be "AES256" or "aws:kms"'
                . ' when ENVIRONMENT=prod.'
            );
        }
    }

    private function assertComplete(): void
    {
        $required = [
            'S3_BUCKET' => $this->bucket,
            'S3_REGION' => $this->region,
            'S3_ACCESS_KEY_ID' => $this->accessKeyId,
            'S3_SECRET_ACCESS_KEY' => $this->secretAccessKey,
        ];

        $missing = array_keys(array_filter($required, static fn (string $value): bool => $value === ''));
        if ($missing !== []) {
            throw new RuntimeException(
                'Unsafe storage configuration: STORAGE_DRIVER=s3 requires ' . implode(', ', $missing) . '.'
            );
        }
    }

    private function assertBounded(): void
    {
        if ($this->signedUrlTtl < self::MIN_TTL || $this->signedUrlTtl > self::MAX_TTL) {
            throw new RuntimeException(sprintf(
                'Unsafe storage configuration: S3_SIGNED_URL_TTL must be between %d and %d seconds.',
                self::MIN_TTL,
                self::MAX_TTL,
            ));
        }

        if (!in_array($this->serverSideEncryption, self::ENCRYPTIONS, true)) {
            throw new RuntimeException(
                'Unsafe storage configuration: S3_SERVER_SIDE_ENCRYPTION must be empty, "AES256" or "aws:kms".'
            );
        }
    }

    private function assertEncryptedTransport(string $endpoint, string $variable): void
    {
        if ($endpoint !== '' && !str_starts_with(strtolower($endpoint), 'https://')) {
            throw new RuntimeException(
                'Unsafe production configuration: ' . $variable . ' must use https'
                . ' (S3_INSECURE_ENDPOINT_ALLOWED=true accepts http for a local acceptance environment).'
            );
        }
    }
}
