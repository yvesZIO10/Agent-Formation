<?php

declare(strict_types=1);

namespace Tests\Integration\S3;

use Shared\Infrastructure\Backup\BackupFileMirror;
use Shared\Infrastructure\Backup\BackupVault;
use Shared\Infrastructure\FileSystem\ObjectStorage\BucketInspector;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Shared\Infrastructure\FileSystem\ObjectStorage\S3ClientFactory;

/**
 * C2-07: the user files of the application bucket are copied into the
 * off-site bucket, another bucket with other credentials, and come back
 * from there; C2-08: old sets are pruned off site. Same server as the
 * suite, two buckets.
 */
final class BackupFileMirrorTest extends ObjectStorageTestCase
{
    private const OLD_SET = '20200101T000000Z';
    private const SET = '20260107T120000Z';

    /** Files written through the application live under the uploads prefix of the bucket. */
    private function source(): string
    {
        return ObjectStorageConfiguration::PREFIX_UPLOADS . '/' . $this->prefix . '/';
    }

    private function object(string $key): string
    {
        return ObjectStorageConfiguration::PREFIX_UPLOADS . '/' . $key;
    }

    protected function tearDown(): void
    {
        $vault = $this->vaultConfiguration();
        $client = (new S3ClientFactory())->internal($vault);
        foreach ([self::OLD_SET . '/', self::SET . '/', BackupFileMirror::PREFIX . $this->source()] as $prefix) {
            $objects = $client->listObjectsV2(['Bucket' => $vault->bucket, 'Prefix' => $prefix]);
            foreach ($objects['Contents'] ?? [] as $object) {
                $client->deleteObject(['Bucket' => $vault->bucket, 'Key' => (string) $object['Key']]);
            }
        }
        parent::tearDown();
    }

    public function testTheFilesOfTheApplicationBucketAreMirroredOnceAndComeBack(): void
    {
        $photo = $this->store('photo.png', 'png bytes');
        $report = $this->store('report.pdf', 'pdf bytes');
        $vault = $this->vault();
        $mirror = new BackupFileMirror($vault);

        $first = $mirror->mirror(self::SET, $this->client(), $this->configuration()->bucket, [$this->source()]);
        $second = $mirror->mirror(self::SET, $this->client(), $this->configuration()->bucket, [$this->source()]);

        self::assertSame(['objects' => 2, 'copied' => 2, 'bytes' => 18], $first);
        self::assertSame(
            ['objects' => 2, 'copied' => 0, 'bytes' => 0],
            $second,
            'unchanged objects are not copied again',
        );
        $stored = $vault->list(self::SET . '/');
        self::assertArrayHasKey(self::SET . '/' . BackupFileMirror::INDEX, $stored);
        $mirrored = $vault->list(BackupFileMirror::PREFIX . $this->source());
        self::assertSame(
            [
                BackupFileMirror::PREFIX . $this->object($photo) => 9,
                BackupFileMirror::PREFIX . $this->object($report) => 9,
            ],
            $mirrored,
        );

        // The application loses its files: they come back from the mirror.
        $this->client()->deleteObject([
            'Bucket' => $this->configuration()->bucket,
            'Key' => $this->object($photo),
        ]);
        $this->forget($photo);
        $restored = $mirror->restore(self::SET, $this->client(), $this->configuration()->bucket, false);

        self::assertSame(['restored' => 1, 'bytes' => 9], $restored, 'only the missing object is restored');
        self::assertSame('png bytes', $this->cdn()->read($photo));
    }

    public function testOldSetsArePrunedAndTheMirrorIsKept(): void
    {
        $vault = $this->vault();
        $vault->store(self::OLD_SET . '/manifest.json', $this->stream('{}'));
        $vault->store(self::SET . '/manifest.json', $this->stream('{}'));
        $key = $this->store('kept.txt', 'kept');
        $mirror = new BackupFileMirror($vault);
        $mirror->mirror(self::SET, $this->client(), $this->configuration()->bucket, [$this->source()]);

        $deleted = $vault->prune(30, BackupVault::epoch(self::SET) + 86_400);

        // Another test may leave an empty set directory behind: only ours is checked.
        self::assertContains(self::OLD_SET, $deleted);
        self::assertNotContains(self::SET, $deleted);
        self::assertSame([], $vault->list(self::OLD_SET . '/'));
        self::assertNotEmpty($vault->list(self::SET . '/'));
        $mirrored = $vault->list(BackupFileMirror::PREFIX . $this->object($key));
        self::assertNotEmpty($mirrored, 'the mirror belongs to no set');
    }

    private function vault(): BackupVault
    {
        $configuration = $this->vaultConfiguration();
        (new BucketInspector($configuration, new S3ClientFactory()))->createBucket();

        return new BackupVault($configuration, new S3ClientFactory(), 'test');
    }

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
}
