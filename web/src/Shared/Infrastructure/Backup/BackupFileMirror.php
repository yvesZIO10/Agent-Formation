<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Backup;

use Aws\S3\S3ClientInterface;
use InvalidArgumentException;
use RuntimeException;

/**
 * The user files of the application bucket, mirrored into the off-site
 * bucket (C2-07): one copy per object under files/, refreshed when the
 * object changes, never deleted by the application. Each backup set lists
 * what the application bucket held at that moment in <stamp>/files.index.
 * The copy goes through this process: the two buckets never see each
 * other's credentials.
 */
final class BackupFileMirror
{
    public const PREFIX = 'files/';

    public const INDEX = 'files.index';

    private const STAMP = '#\A[0-9]{8}T[0-9]{6}Z\z#';

    public function __construct(private BackupVault $vault)
    {
    }

    /**
     * @param list<string> $prefixes The prefixes of the user files in the application bucket
     * @return array{objects: int, copied: int, bytes: int}
     */
    public function mirror(string $stamp, S3ClientInterface $source, string $sourceBucket, array $prefixes): array
    {
        $this->assertStamp($stamp);
        $mirrored = $this->etags($this->vault->client(), $this->vault->bucket(), self::PREFIX);
        $index = '';
        $objects = 0;
        $copied = 0;
        $bytes = 0;

        foreach ($prefixes as $prefix) {
            foreach ($this->objects($source, $sourceBucket, $prefix) as $key => $object) {
                $objects++;
                $index .= $key . "\t" . $object['size'] . "\t" . $object['etag'] . "\n";
                if (($mirrored[self::PREFIX . $key] ?? null) === $object['etag']) {
                    continue;
                }

                $this->copy(
                    $source,
                    $sourceBucket,
                    $key,
                    $this->vault->client(),
                    $this->vault->bucket(),
                    self::PREFIX . $key,
                );
                $copied++;
                $bytes += $object['size'];
            }
        }

        $this->vault->store($stamp . '/' . self::INDEX, $this->memory($index));

        return ['objects' => $objects, 'copied' => $copied, 'bytes' => $bytes];
    }

    /**
     * Puts back into the application bucket the files listed by a set, from
     * the mirror. Objects already present with the same content are left
     * untouched; with $replace every listed object is written again.
     *
     * @return array{restored: int, bytes: int}
     */
    public function restore(string $stamp, S3ClientInterface $target, string $targetBucket, bool $replace): array
    {
        $this->assertStamp($stamp);
        $index = $this->memory('');
        $this->vault->fetch($stamp . '/' . self::INDEX, $index);
        rewind($index);
        $present = $replace ? [] : $this->etags($target, $targetBucket, '');
        $restored = 0;
        $bytes = 0;

        while (($line = fgets($index)) !== false) {
            [$key, $size, $etag] = array_pad(explode("\t", rtrim($line, "\r\n"), 3), 3, '');
            if ($key === '' || ($present[$key] ?? null) === $etag) {
                continue;
            }

            $this->copy(
                $this->vault->client(),
                $this->vault->bucket(),
                self::PREFIX . $key,
                $target,
                $targetBucket,
                $key,
            );
            $restored++;
            $bytes += (int) $size;
        }
        fclose($index);

        return ['restored' => $restored, 'bytes' => $bytes];
    }

    /** @return iterable<string, array{size: int, etag: string}> */
    private function objects(S3ClientInterface $client, string $bucket, string $prefix): iterable
    {
        $pages = $client->getPaginator('ListObjectsV2', ['Bucket' => $bucket, 'Prefix' => $prefix]);
        foreach ($pages as $page) {
            foreach ($page['Contents'] ?? [] as $object) {
                $key = (string) $object['Key'];
                if (str_ends_with($key, '/')) {
                    continue;
                }
                yield $key => ['size' => (int) $object['Size'], 'etag' => trim((string) ($object['ETag'] ?? ''), '"')];
            }
        }
    }

    /** @return array<string, string> ETag of every object under the prefix, by key. */
    private function etags(S3ClientInterface $client, string $bucket, string $prefix): array
    {
        $etags = [];
        foreach ($this->objects($client, $bucket, $prefix) as $key => $object) {
            $etags[$key] = $object['etag'];
        }

        return $etags;
    }

    private function copy(
        S3ClientInterface $source,
        string $sourceBucket,
        string $sourceKey,
        S3ClientInterface $target,
        string $targetBucket,
        string $targetKey,
    ): void {
        $result = $source->getObject(['Bucket' => $sourceBucket, 'Key' => $sourceKey]);
        $options = ['params' => []];
        if ($target === $this->vault->client() && $this->vault->encryption() !== '') {
            $options['params']['ServerSideEncryption'] = $this->vault->encryption();
        }
        if (is_string($result['ContentType'] ?? null) && $result['ContentType'] !== '') {
            $options['params']['ContentType'] = $result['ContentType'];
        }

        $body = $this->vault->seekable($result['Body']->detach());
        $target->upload($targetBucket, $targetKey, $body, 'private', $options);
    }

    /** @return resource */
    private function memory(string $contents)
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('The file index cannot be handled in memory.');
        }
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }

    private function assertStamp(string $stamp): void
    {
        if (preg_match(self::STAMP, $stamp) !== 1) {
            throw new InvalidArgumentException('Invalid backup set, expected a UTC timestamp like 20260101T000000Z.');
        }
    }
}
