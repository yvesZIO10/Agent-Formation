<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Backup;

use Aws\S3\S3ClientInterface;
use InvalidArgumentException;
use RuntimeException;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Shared\Infrastructure\FileSystem\ObjectStorage\S3ClientFactory;

/**
 * Off-site copy of the backups (US-081): a bucket distinct from the one of
 * the application, reached with its own credentials. Backups arrive already
 * encrypted; this class only moves bytes.
 */
final class BackupVault
{
    private const NAME = '#\A[0-9]{8}T[0-9]{6}Z/[A-Za-z0-9][A-Za-z0-9._-]{0,80}\z#';

    private const STAMP = '#\A[0-9]{8}T[0-9]{6}Z\z#';

    private S3ClientInterface $client;

    public function __construct(
        private ObjectStorageConfiguration $configuration,
        S3ClientFactory $clients,
        string $environment,
    ) {
        if (!$configuration->usesObjectStorage()) {
            throw new RuntimeException('No off-site backup bucket is configured (BACKUP_S3_BUCKET).');
        }

        $this->assertUsable($environment);
        $this->client = $clients->internal($configuration);
    }

    /**
     * Deletes the backup sets older than the retention, when the
     * credentials allow it (C2-08). The mirror of the files is kept: it
     * belongs to no set. Returns the stamps deleted.
     *
     * @return list<string>
     */
    public function prune(int $retentionDays, ?int $now = null): array
    {
        if ($retentionDays < 1) {
            throw new InvalidArgumentException('The retention must be at least one day.');
        }

        $limit = ($now ?? time()) - $retentionDays * 86_400;
        $deleted = [];
        foreach ($this->sets() as $stamp) {
            if (self::epoch($stamp) >= $limit) {
                continue;
            }
            $names = array_keys($this->list($stamp . '/'));
            foreach (array_chunk($names, 1000) as $chunk) {
                $this->client->deleteObjects([
                    'Bucket' => $this->configuration->bucket,
                    'Delete' => ['Objects' => array_map(static fn (string $name): array => ['Key' => $name], $chunk)],
                ]);
            }
            $deleted[] = $stamp;
        }

        return $deleted;
    }

    /** @return list<string> The stamps of the sets stored off site, oldest first. */
    public function sets(): array
    {
        $stamps = [];
        $pages = $this->client->getPaginator(
            'ListObjectsV2',
            ['Bucket' => $this->configuration->bucket, 'Delimiter' => '/'],
        );
        foreach ($pages as $page) {
            foreach ($page['CommonPrefixes'] ?? [] as $prefix) {
                $stamp = rtrim((string) $prefix['Prefix'], '/');
                if (preg_match(self::STAMP, $stamp) === 1) {
                    $stamps[] = $stamp;
                }
            }
        }
        sort($stamps);

        return $stamps;
    }

    /** The UTC time a stamp names. */
    public static function epoch(string $stamp): int
    {
        return (int) gmmktime(
            (int) substr($stamp, 9, 2),
            (int) substr($stamp, 11, 2),
            (int) substr($stamp, 13, 2),
            (int) substr($stamp, 4, 2),
            (int) substr($stamp, 6, 2),
            (int) substr($stamp, 0, 4),
        );
    }

    private function assertUsable(string $environment): void
    {
        $required = [
            'BACKUP_S3_REGION' => $this->configuration->region,
            'BACKUP_S3_ACCESS_KEY_ID' => $this->configuration->accessKeyId,
            'BACKUP_S3_SECRET_ACCESS_KEY' => $this->configuration->secretAccessKey(),
        ];
        $missing = array_keys(array_filter($required, static fn (string $value): bool => $value === ''));
        if ($missing !== []) {
            throw new RuntimeException('The off-site backup bucket requires ' . implode(', ', $missing) . '.');
        }

        $endpoint = strtolower($this->configuration->endpoint);
        $encrypted = $endpoint === '' || str_starts_with($endpoint, 'https://');
        if (strtolower(trim($environment)) === 'prod' && !$encrypted && !$this->configuration->insecureEndpoint) {
            throw new RuntimeException(
                'BACKUP_S3_ENDPOINT must use https in production'
                . ' (BACKUP_S3_INSECURE_ENDPOINT_ALLOWED=true accepts http for a local acceptance environment).'
            );
        }
    }

    /**
     * @param resource $stream
     * @return int Size of the stored object in bytes
     */
    public function store(string $name, $stream): int
    {
        $options = ['params' => []];
        if ($this->configuration->serverSideEncryption !== '') {
            $options['params']['ServerSideEncryption'] = $this->configuration->serverSideEncryption;
        }

        $this->client->upload(
            $this->configuration->bucket,
            $this->key($name),
            $this->seekable($stream),
            'private',
            $options,
        );

        return $this->size($name);
    }

    /**
     * The storage client needs to know the size of what it sends, which a
     * pipe cannot tell: the backup goes through a buffer, in memory up to
     * 8 MB and in a temporary file beyond.
     *
     * @param resource $stream
     * @return resource
     */
    public function seekable($stream)
    {
        $buffer = fopen('php://temp/maxmemory:8388608', 'w+b');
        if ($buffer === false || stream_copy_to_stream($stream, $buffer) === false) {
            throw new RuntimeException('The backup could not be read.');
        }
        rewind($buffer);

        return $buffer;
    }

    /** The bucket of the backups, for the mirror of the files (C2-07). */
    public function bucket(): string
    {
        return $this->configuration->bucket;
    }

    public function client(): S3ClientInterface
    {
        return $this->client;
    }

    public function encryption(): string
    {
        return $this->configuration->serverSideEncryption;
    }

    /** @param resource $stream */
    public function fetch(string $name, $stream): int
    {
        $result = $this->client->getObject([
            'Bucket' => $this->configuration->bucket,
            'Key' => $this->key($name),
        ]);

        $written = 0;
        $body = $result['Body'];
        while (!$body->eof()) {
            $written += (int) fwrite($stream, $body->read(1024 * 1024));
        }

        return $written;
    }

    /**
     * @param string $prefix A set ("<stamp>/") to list one set only; the mirror of the files is under files/
     * @return array<string, int> Size in bytes of each stored object, by name.
     */
    public function list(string $prefix = ''): array
    {
        $objects = [];
        $pages = $this->client->getPaginator(
            'ListObjectsV2',
            ['Bucket' => $this->configuration->bucket, 'Prefix' => $prefix],
        );
        foreach ($pages as $page) {
            foreach ($page['Contents'] ?? [] as $object) {
                $objects[(string) $object['Key']] = (int) $object['Size'];
            }
        }
        ksort($objects);

        return $objects;
    }

    private function size(string $name): int
    {
        $head = $this->client->headObject([
            'Bucket' => $this->configuration->bucket,
            'Key' => $this->key($name),
        ]);

        return (int) $head['ContentLength'];
    }

    /** A backup is named <timestamp>/<artifact>: nothing else is accepted. */
    private function key(string $name): string
    {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new InvalidArgumentException('Invalid backup name, expected <timestamp>/<artifact>.');
        }

        return $name;
    }
}
