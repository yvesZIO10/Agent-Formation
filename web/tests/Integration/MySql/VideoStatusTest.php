<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Infrastructure\MediaStore;
use Agent\Infrastructure\MediaWorkerHeartbeat;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

/**
 * The card Vidéos of Statut (mise en service pilote, PR 2): the storage reached with its key, the player allowed to
 * read it from the domain, the media worker seen at its last call. Against the real storage of the stack.
 */
final class VideoStatusTest extends HttpTestCase
{
    private UserEntity $admin;
    private string $seen;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->user('root@platform.test');
        $this->admin->setRole(Role::ADMIN);
        $this->em()->flush();
        $this->seen = (string) $this->service('config.dirs.private') . '/media-worker.seen';
        @unlink($this->seen);
    }

    protected function tearDown(): void
    {
        @unlink($this->seen);
        parent::tearDown();
    }

    public function testTheStorageIsReachedAndThePlayerMayReadIt(): void
    {
        $store = $this->service(MediaStore::class);
        $store->put('status/ping.txt', 'ping', 'text/plain');

        $videos = $this->videos();

        self::assertTrue($videos['storage']);
        self::assertSame([$store->bucket(), 'storage'], [$videos['bucket'], $videos['host']]);
        self::assertTrue($videos['browser'], 'the local storage allows every origin');
        self::assertStringNotContainsString((string) getenv('MEDIA_S3_SECRET_KEY'), json_encode($videos) ?: '', 'never a key');
    }

    public function testAWrongKeyOrAnAbsentStorageIsSeen(): void
    {
        $bucket = $this->service(MediaStore::class)->bucket();

        self::assertFalse((new MediaStore('http://storage:8333', null, $bucket, 'wrong-key', 'wrong-secret'))->reachable());
        $absent = new MediaStore('http://storage:1', null, $bucket, 'key', 'secret');
        self::assertFalse($absent->reachable());
        self::assertFalse($absent->readableFrom('https://app.example.test'));
        self::assertFalse((new MediaStore('', null, $bucket, '', ''))->reachable(), 'not configured');
    }

    public function testTheWorkerIsSeenOnlyAtItsOwnCall(): void
    {
        self::assertSame(['missing', null], [$this->videos()['worker'], $this->videos()['worker_seen_at']]);

        // Anyone else gets a 404, and is no sign of life.
        $this->request('POST', '/api/media-worker/jobs/next', null, '{}', ['Authorization' => 'Bearer ' . str_repeat('x', 40)]);
        self::assertSame('missing', $this->videos()['worker']);

        $token = trim((string) ($_ENV['MEDIA_WORKER_TOKEN'] ?? getenv('MEDIA_WORKER_TOKEN')));
        $this->request('POST', '/api/media-worker/jobs/next', null, '{}', ['Authorization' => "Bearer {$token}"]);
        $videos = $this->videos();
        self::assertSame('healthy', $videos['worker']);
        self::assertNotNull($videos['worker_seen_at']);
        self::assertSame($this->service(MediaWorkerHeartbeat::class)->last(), strtotime((string) $videos['worker_seen_at']));
    }

    public function testASilentWorkerIsBusyThenStale(): void
    {
        touch($this->seen, time() - 10 * 60);
        self::assertSame('busy', $this->videos()['worker'], 'it may be preparing a long video');

        touch($this->seen, time() - 31 * 60);
        self::assertSame('stale', $this->videos()['worker'], 'past 30 minutes the platform gives its job up');
    }

    /** What the outside monitor reads (PR 4): one boolean per service, never a host nor a key. */
    public function testTheHealthTellsAStoppedWorker(): void
    {
        $store = $this->service(MediaStore::class);
        $store->put('status/ping.txt', 'ping', 'text/plain');
        $response = $this->request('GET', '/health', null);
        $checks = $this->json($response)['checks'];

        self::assertSame(503, $response->getStatusCode(), 'no worker call yet');
        self::assertFalse($checks['video_worker']);
        self::assertArrayHasKey('scheduled_tasks', $checks);
        self::assertTrue($checks['video_storage']);
        self::assertArrayNotHasKey('backup', $checks, 'the backup is watched on the server only');
        self::assertStringNotContainsString($store->bucket(), (string) $response->getBody());
        self::assertStringNotContainsString(':8333', (string) $response->getBody());
    }

    public function testACustomerNeverSeesIt(): void
    {
        self::assertSame(401, $this->request('GET', '/admin/api/status', $this->company('alpha')->owner)->getStatusCode());
    }

    /** @return array<string,mixed> */
    private function videos(): array
    {
        return $this->json($this->request('GET', '/admin/api/status', $this->admin))['videos'];
    }
}
