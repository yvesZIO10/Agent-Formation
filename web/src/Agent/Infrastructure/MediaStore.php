<?php

declare(strict_types=1);

namespace Agent\Infrastructure;

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use RuntimeException;
use Symfony\Component\HttpClient\HttpClient;
use Throwable;

/**
 * The videos, in a private S3 bucket (SeaweedFS in recette, Cloudflare R2 on the server). Two addresses:
 * the platform and the worker talk to the inside one; the links signed for a
 * workstation or a browser carry the public one. Nothing here is ever public:
 * every link is signed and short.
 */
class MediaStore
{
    private ?S3Client $inside = null;
    private ?S3Client $outside = null;
    private bool $bucketChecked = false;

    public function __construct(
        private ?string $endpoint = null,
        private ?string $publicEndpoint = null,
        private ?string $bucket = null,
        private ?string $accessKey = null,
        private ?string $secretKey = null,
        // R2 reads it as its own region, « auto ».
        private string $region = 'us-east-1',
    ) {
        $this->endpoint ??= self::env('MEDIA_S3_ENDPOINT');
        $this->publicEndpoint ??= self::env('MEDIA_S3_PUBLIC_ENDPOINT') ?: $this->endpoint;
        $this->bucket ??= self::env('MEDIA_S3_BUCKET') ?: 'agent-formation';
        $this->accessKey ??= self::env('MEDIA_S3_ACCESS_KEY');
        $this->secretKey ??= self::env('MEDIA_S3_SECRET_KEY');
    }

    /** Only studio links use this address. Browser and workstation links keep their public host. */
    public function forFilmStudio(): self
    {
        $endpoint = self::env('FILM_S3_ENDPOINT');
        if (
            $endpoint === '' && $this->publicEndpoint === 'http://127.0.0.1:8333'
            && $this->endpoint === 'http://storage:8333' && is_file('/.dockerenv')
        ) {
            $endpoint = 'http://host.docker.internal:8333';
        }
        if ($endpoint === '') {
            return $this;
        }
        $studio = clone $this;
        $studio->publicEndpoint = $endpoint;
        $studio->outside = null;

        return $studio;
    }

    public function isConfigured(): bool
    {
        return $this->endpoint !== '' && $this->accessKey !== '' && $this->secretKey !== '';
    }

    public function bucket(): string
    {
        return (string) $this->bucket;
    }

    /** The host of the storage, for the super-admin (Statut): never a key. */
    public function host(): string
    {
        return (string) parse_url((string) $this->endpoint, PHP_URL_HOST);
    }

    /** Can the platform list the bucket with its key? One object at most, one try: Statut waits for it. */
    public function reachable(): bool
    {
        try {
            $this->client()->listObjectsV2([
                'Bucket' => $this->bucket, 'MaxKeys' => 1, '@retries' => 0, '@http' => ['timeout' => 5, 'connect_timeout' => 3],
            ]);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Does the bucket let a page of the platform read it? The player fetches the segments of a video from the storage
     * itself, so the bucket needs a CORS rule for the domain (docs/EXPLOITATION.md). Asked as a browser asks, on the
     * inside address: the rule belongs to the bucket.
     */
    public function readableFrom(string $origin): bool
    {
        try {
            self::checkEndpoint((string) $this->endpoint);
            $response = HttpClient::create(['timeout' => 5])->request(
                'OPTIONS',
                rtrim((string) $this->endpoint, '/') . '/' . rawurlencode((string) $this->bucket) . '/health',
                ['headers' => ['Origin' => $origin, 'Access-Control-Request-Method' => 'GET']],
            );
            $allowed = $response->getHeaders(false)['access-control-allow-origin'][0] ?? '';
        } catch (Throwable) {
            return false;
        }

        return in_array($allowed, ['*', $origin], true);
    }

    public function createUpload(string $key, string $type = 'video/mp4'): string
    {
        $this->ensureBucket();

        return (string) $this->client()->createMultipartUpload([
            'Bucket' => $this->bucket, 'Key' => $key, 'ContentType' => $type,
        ])['UploadId'];
    }

    /** One part written by the platform itself: a file of a course, sent by the browser piece by piece. */
    public function uploadPart(string $key, string $uploadId, int $part, string $bytes): void
    {
        $this->client()->uploadPart([
            'Bucket' => $this->bucket, 'Key' => $key, 'UploadId' => $uploadId, 'PartNumber' => $part, 'Body' => $bytes,
        ]);
    }

    /**
     * An object as a stream, whole or one range of it (`bytes=0-1023`), never loaded in memory:
     * what the platform serves itself, under its own address.
     *
     * @return array{body:\Psr\Http\Message\StreamInterface,length:int,range:?string}|null Null when there is none, or no such range.
     */
    public function stream(string $key, ?string $range = null): ?array
    {
        try {
            $object = $this->client()->getObject(array_filter(['Bucket' => $this->bucket, 'Key' => $key, 'Range' => $range])
                // Read as it is sent on: the object is not fetched whole before the first byte leaves.
                + ['@http' => ['stream' => true]]);
        } catch (S3Exception) {
            return null;
        }

        return [
            'body' => $object['Body'],
            'length' => (int) $object['ContentLength'],
            'range' => isset($object['ContentRange']) ? (string) $object['ContentRange'] : null,
        ];
    }

    /** A link the workstation PUTs one part to, without its token. */
    public function partUrl(string $key, string $uploadId, int $part, int $seconds): string
    {
        $command = $this->publicClient()->getCommand('UploadPart', [
            'Bucket' => $this->bucket, 'Key' => $key, 'UploadId' => $uploadId, 'PartNumber' => $part,
        ]);

        return (string) $this->publicClient()->createPresignedRequest($command, "+{$seconds} seconds")->getUri();
    }

    /** @return array<int,array{etag:string,size:int}> The parts the storage holds, by number. */
    public function parts(string $key, string $uploadId): array
    {
        $parts = [];
        $marker = 0;
        do {
            $page = $this->client()->listParts(['Bucket' => $this->bucket, 'Key' => $key, 'UploadId' => $uploadId, 'PartNumberMarker' => $marker]);
            foreach ($page['Parts'] ?? [] as $part) {
                $parts[(int) $part['PartNumber']] = ['etag' => trim((string) $part['ETag'], '"'), 'size' => (int) $part['Size']];
            }
            $marker = (int) ($page['NextPartNumberMarker'] ?? 0);
        } while (!empty($page['IsTruncated']));

        return $parts;
    }

    /** @param array<int,string> $etags by part number */
    public function complete(string $key, string $uploadId, array $etags): void
    {
        ksort($etags);
        $this->client()->completeMultipartUpload([
            'Bucket' => $this->bucket, 'Key' => $key, 'UploadId' => $uploadId,
            'MultipartUpload' => ['Parts' => array_map(
                static fn(int $n, string $etag): array => ['PartNumber' => $n, 'ETag' => '"' . trim($etag, '"') . '"'],
                array_keys($etags),
                array_values($etags),
            )],
        ]);
    }

    public function abort(string $key, string $uploadId): void
    {
        try {
            $this->client()->abortMultipartUpload(['Bucket' => $this->bucket, 'Key' => $key, 'UploadId' => $uploadId]);
        } catch (S3Exception) {
            // Already gone.
        }
    }

    /** The size of an object, or null when there is none. */
    public function size(string $key): ?int
    {
        try {
            return (int) $this->client()->headObject(['Bucket' => $this->bucket, 'Key' => $key])['ContentLength'];
        } catch (S3Exception) {
            return null;
        }
    }

    public function read(string $key): string
    {
        return (string) $this->client()->getObject(['Bucket' => $this->bucket, 'Key' => $key])['Body'];
    }

    /** A short link to read an object: from the public address, or the inside one for the worker. */
    public function getUrl(string $key, int $seconds, bool $inside = false): string
    {
        $client = $inside ? $this->client() : $this->publicClient();
        $command = $client->getCommand('GetObject', ['Bucket' => $this->bucket, 'Key' => $key]);

        return (string) $client->createPresignedRequest($command, "+{$seconds} seconds")->getUri();
    }

    /** One object written by the platform itself: a track of the voice-over. */
    public function put(string $key, string $bytes, string $type): void
    {
        $this->ensureBucket();
        $this->client()->putObject(['Bucket' => $this->bucket, 'Key' => $key, 'Body' => $bytes, 'ContentType' => $type]);
    }

    /**
     * Server-side S3 copy between two keys in the same bucket (e.g. cloud capture MP4 -> asset `sourceKey()`).
     * Returns false cleanly when storage is unreachable (e.g. offline unit tests).
     */
    public function copy(string $sourceKey, string $destinationKey): bool
    {
        if (!$this->isConfigured() || $sourceKey === '' || $destinationKey === '') {
            return false;
        }

        $encodedSource = rawurlencode((string) $this->bucket) . '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($sourceKey, '/'))));
        try {
            $this->client()->copyObject([
                'Bucket' => $this->bucket,
                'CopySource' => $encodedSource,
                'Key' => $destinationKey,
                '@retries' => 0,
                '@http' => ['timeout' => 15, 'connect_timeout' => 3],
            ]);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Streams a local file of any size (up to multi-GB) into the bucket without loading it into RAM.
     * Uses direct streaming `putObject` for files <= 16 MB and S3 multipart upload in 8 MB chunks above that.
     */
    public function putFile(string $key, string $localPath, string $type = 'video/mp4'): void
    {
        if (!is_file($localPath)) {
            throw new RuntimeException('Fichier local introuvable pour le stockage média.');
        }
        $this->ensureBucket();
        $size = (int) filesize($localPath);
        if ($size <= 0) {
            throw new RuntimeException('Le fichier média est vide.');
        }

        $partBytes = 8 * 1024 * 1024;
        if ($size <= 16 * 1024 * 1024) {
            $fh = fopen($localPath, 'rb');
            if ($fh === false) {
                throw new RuntimeException('Impossible de lire le fichier média.');
            }
            try {
                $this->client()->putObject([
                    'Bucket' => $this->bucket,
                    'Key' => $key,
                    'Body' => $fh,
                    'ContentType' => $type,
                    'ContentLength' => $size,
                ]);
            } finally {
                fclose($fh);
            }

            return;
        }

        $uploadId = $this->createUpload($key, $type);
        $fh = fopen($localPath, 'rb');
        if ($fh === false) {
            $this->abort($key, $uploadId);
            throw new RuntimeException('Impossible de lire le fichier média.');
        }
        try {
            $etags = [];
            $partNo = 1;
            while (!feof($fh)) {
                $chunk = '';
                while (strlen($chunk) < $partBytes && !feof($fh)) {
                    $buf = fread($fh, $partBytes - strlen($chunk));
                    if ($buf === false || $buf === '') {
                        break;
                    }
                    $chunk .= $buf;
                }
                if ($chunk === '') {
                    break;
                }
                $res = $this->client()->uploadPart([
                    'Bucket' => $this->bucket,
                    'Key' => $key,
                    'UploadId' => $uploadId,
                    'PartNumber' => $partNo,
                    'Body' => $chunk,
                ]);
                $etags[$partNo] = trim((string) ($res['ETag'] ?? ''), '"');
                $partNo++;
            }
            $this->complete($key, $uploadId, $etags);
        } catch (Throwable $e) {
            $this->abort($key, $uploadId);
            throw $e;
        } finally {
            fclose($fh);
        }
    }

    /** Deletes a single object from the bucket (no-op if already absent). */
    public function delete(string $key): void
    {
        try {
            $this->client()->deleteObject(['Bucket' => $this->bucket, 'Key' => $key]);
        } catch (S3Exception) {
            // Already gone.
        }
    }

    /**
     * Lists keys and byte sizes under a prefix (used for workspace persistent memory).
     *
     * @return list<array{key:string,size:int,modified:?string}>
     */
    public function listKeys(string $prefix, int $maxKeys = 100): array
    {
        try {
            $page = $this->client()->listObjectsV2([
                'Bucket' => $this->bucket,
                'Prefix' => $prefix,
                'MaxKeys' => max(1, min(1000, $maxKeys)),
            ]);
        } catch (S3Exception) {
            return [];
        }
        $out = [];
        foreach ($page['Contents'] ?? [] as $obj) {
            if (is_string($obj['Key'] ?? null)) {
                $out[] = [
                    'key' => $obj['Key'],
                    'size' => (int) ($obj['Size'] ?? 0),
                    'modified' => ($obj['LastModified'] ?? null) instanceof \DateTimeInterface ? $obj['LastModified']->format(\DateTimeInterface::ATOM) : null,
                ];
            }
        }

        return $out;
    }

    /** A link to write one object from inside: what the worker made of a video. */
    /** A short link to write an object: from inside for the worker, from the public address for a workstation. */
    public function putUrl(string $key, int $seconds, bool $public = false): string
    {
        $this->ensureBucket();
        $client = $public ? $this->publicClient() : $this->client();
        $command = $client->getCommand('PutObject', ['Bucket' => $this->bucket, 'Key' => $key]);

        return (string) $client->createPresignedRequest($command, "+{$seconds} seconds")->getUri();
    }

    /** Every object under a prefix: a video and what was made of it. */
    public function deletePrefix(string $prefix): void
    {
        if (!str_ends_with($prefix, '/')) {
            throw new RuntimeException('A prefix ends with a slash.');
        }
        $token = null;
        do {
            $page = $this->client()->listObjectsV2(array_filter(['Bucket' => $this->bucket, 'Prefix' => $prefix, 'ContinuationToken' => $token]));
            $keys = array_map(static fn(array $o): array => ['Key' => $o['Key']], $page['Contents'] ?? []);
            if ($keys !== []) {
                $this->client()->deleteObjects(['Bucket' => $this->bucket, 'Delete' => ['Objects' => $keys, 'Quiet' => true]]);
            }
            $token = $page['NextContinuationToken'] ?? null;
        } while ($token !== null);
    }

    private function ensureBucket(): void
    {
        if ($this->bucketChecked) {
            return;
        }
        $marker = sys_get_temp_dir() . '/demobox_s3_bucket_' . sha1((string) $this->endpoint . "\0" . (string) $this->bucket);
        $mtime = @filemtime($marker);
        if (is_int($mtime) && time() - $mtime < 600) {
            $this->bucketChecked = true;

            return;
        }
        // A key of R2 limited to its bucket may not ask about the bucket: a refusal means it is there.
        if (!$this->client()->doesBucketExistV2((string) $this->bucket, true)) {
            $this->client()->createBucket(['Bucket' => $this->bucket]);
        }
        @touch($marker);
        $this->bucketChecked = true;
    }

    private function client(): S3Client
    {
        return $this->inside ??= $this->make((string) $this->endpoint);
    }

    private function publicClient(): S3Client
    {
        return $this->outside ??= $this->make((string) $this->publicEndpoint);
    }

    private function make(string $endpoint): S3Client
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('The video storage is not configured.');
        }
        self::checkEndpoint($endpoint);

        return new S3Client([
            'version' => 'latest',
            'region' => $this->region,
            'endpoint' => $endpoint,
            'use_path_style_endpoint' => true,
            'credentials' => ['key' => $this->accessKey, 'secret' => $this->secretKey],
            // The checksums only where S3 requires them, as before the SDK of 2025: the parts sent by a workstation
            // through a signed link carry none, and an S3 other than AWS may refuse the ones the SDK adds by default.
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
        ]);
    }

    /**
     * HTTPS, except for a host of the Docker network (no dot), the machine itself
     * or a private address: the recette and the sandbox, never the Internet.
     */
    public static function checkEndpoint(string $endpoint): void
    {
        $scheme = parse_url($endpoint, PHP_URL_SCHEME);
        $host = (string) parse_url($endpoint, PHP_URL_HOST);
        if ($endpoint === 'http://host.docker.internal:8333' || $scheme === 'https') {
            return;
        }
        $private = filter_var($host, FILTER_VALIDATE_IP) !== false
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        if ($scheme === 'http' && ($private || ($host !== '' && !str_contains($host, '.')))) {
            return;
        }
        throw new RuntimeException('The video storage requires HTTPS.');
    }

    private static function env(string $name): string
    {
        $value = $_ENV[$name] ?? getenv($name);

        return is_string($value) ? trim($value) : '';
    }
}
