<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\MediaJobs;
use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;
use Shared\Infrastructure\Crypto\EncrypterInterface;

/**
 * The media worker takes the videos sent by the workstations, one try at a
 * time, writes what it makes under the video's prefix only, and hands the key
 * of the segments to the platform, which keeps it encrypted.
 */
final class MediaWorkerJobsTest extends AgentTestCase
{
    private string $token;
    private string $asset;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = trim((string) ($_ENV['MEDIA_WORKER_TOKEN'] ?? getenv('MEDIA_WORKER_TOKEN')));
        self::assertGreaterThanOrEqual(32, strlen($this->token), 'MEDIA_WORKER_TOKEN comes from .env.media');

        $agent = $this->paired()['token'];
        $request = $this->trainingRequest();
        $requests = "/api/workspaces/{$this->c->id()}/training-requests";
        $exploration = $this->json($this->agent('POST', '/api/agent/runs', $agent, ['request_id' => $request]))['id'];
        $this->agent('PUT', "/api/agent/runs/$exploration/scenario", $agent, ['scenario' => ['etapes' => [['action' => 'left_click', 'cible' => 'OK']]]]);
        $this->agent('PATCH', "/api/agent/runs/$exploration", $agent, ['status' => 'succeeded']);
        $this->request('PATCH', "$requests/$request", $this->c->creator, ['decision' => 'validated']);
        $this->request('PATCH', "$requests/$request", $this->c->creator, ['decision' => 'recording']);
        $recording = $this->json($this->agent('POST', '/api/agent/runs', $agent, ['request_id' => $request]))['id'];

        $video = 'une vidéo de test';
        $upload = $this->json($this->agent('POST', "/api/agent/runs/$recording/video", $agent, [
            'size' => strlen($video), 'sha256' => hash('sha256', $video), 'duration_ms' => 3000,
            'chapters' => [['step' => 1, 'start_ms' => 0, 'end_ms' => 3000]],
        ]));
        (new Client())->put($upload['parts'][0]['url'], ['body' => $video]);
        $this->agent('POST', "/api/agent/runs/$recording/video/complete", $agent);
        $this->asset = $upload['asset_id'];
    }

    public function testOnlyTheWorkerOfThePlatformIsAnswered(): void
    {
        $wrong = ($this->token[0] === 'a' ? 'b' : 'a') . substr($this->token, 1);
        self::assertSame(404, $this->worker('/jobs/next', [], $wrong)->getStatusCode());
        self::assertSame(404, $this->worker('/jobs/next', [], '')->getStatusCode());
        $proxied = $this->request('POST', '/api/media-worker/jobs/next', null, [], ['Authorization' => "Bearer {$this->token}", 'X-Forwarded-For' => '203.0.113.9']);
        self::assertSame(404, $proxied->getStatusCode(), 'never through a proxy: the call came from outside');
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT attempts FROM media_asset'), 'nothing was taken');
    }

    public function testAVideoIsTakenOnceMadeThenReady(): void
    {
        $job = $this->worker('/jobs/next');
        self::assertSame(200, $job->getStatusCode(), (string) $job->getBody());
        $job = $this->json($job);
        self::assertSame([$this->asset, 1, 3000], [$job['id'], $job['attempt'], $job['duration_ms']]);
        self::assertSame('une vidéo de test', (string) (new Client())->get($job['source_url'])->getBody());
        self::assertSame(204, $this->worker('/jobs/next')->getStatusCode(), 'taken: another worker gets nothing');

        foreach ([['../source.mp4'], ['source.mp4'], ['Majuscule.ts'], []] as $files) {
            self::assertSame(422, $this->worker("/jobs/{$this->asset}/uploads", ['files' => $files])->getStatusCode(), json_encode($files) ?: '');
        }
        $urls = $this->json($this->worker("/jobs/{$this->asset}/uploads", ['files' => ['720p.m3u8', '720p_0000.ts', 'poster.jpg']]))['urls'];
        self::assertStringContainsString("/media/{$this->c->id()}/{$this->asset}/hls/720p.m3u8", $urls['720p.m3u8'], 'under the video prefix only');
        (new Client())->put($urls['720p.m3u8'], ['body' => "#EXTM3U\n#EXT-X-KEY:METHOD=AES-128,URI=\"key\"\n720p_0000.ts\n#EXT-X-ENDLIST\n"]);

        $key = random_bytes(16);
        $made = ['duration_ms' => 2960, 'renditions' => [['playlist' => '720p.m3u8', 'height' => 720, 'width' => 1280, 'bandwidth' => 900_000]],
            'poster' => 'poster.jpg', 'thumbnails' => ['1' => 'thumb_1.jpg'], 'key' => base64_encode($key)];
        self::assertSame(422, $this->worker("/jobs/{$this->asset}/complete", ['key' => base64_encode('court')] + $made)->getStatusCode());
        $missing = ['renditions' => [['playlist' => '1080p.m3u8', 'height' => 1080]]] + $made;
        self::assertSame(422, $this->worker("/jobs/{$this->asset}/complete", $missing)->getStatusCode(), 'a playlist must be in the storage');

        $done = $this->worker("/jobs/{$this->asset}/complete", $made);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());
        $row = $this->connection()->fetchAssociative('SELECT status, duration_ms, hls_key, output FROM media_asset');
        self::assertSame(['ready', 2960], [$row['status'], (int) $row['duration_ms']]);
        self::assertStringNotContainsString(base64_encode($key), (string) $row['hls_key'], 'the key is kept encrypted');
        self::assertSame($key, $this->service(EncrypterInterface::class)->decrypt((string) $row['hls_key'], 'media_key:' . $this->asset));
        // Its staged guide comes next (retours du 10/11): a job of its own, which only takes the files it rendered.
        self::assertSame('pending', $this->connection()->fetchOne('SELECT render FROM media_asset'));
        self::assertSame(422, $this->worker("/jobs/{$this->asset}/complete", $made)->getStatusCode(), 'the video is not prepared twice');
    }

    public function testAFailedTryComesBackThenTheLastGivesTheQuotaBack(): void
    {
        for ($try = 1; $try <= MediaJobs::MAX_ATTEMPTS; $try++) {
            $job = $this->json($this->worker('/jobs/next'));
            self::assertSame($try, $job['attempt'], 'a failed try is taken again at once');
            $this->worker("/jobs/{$this->asset}/fail", ['reason' => 'ffmpeg : codec inconnu']);
        }
        self::assertSame(204, $this->worker('/jobs/next')->getStatusCode());
        $row = $this->connection()->fetchAssociative('SELECT status, failure_reason FROM media_asset');
        self::assertSame(['failed', 'ffmpeg : codec inconnu'], [$row['status'], $row['failure_reason']]);
        self::assertSame(
            [0, 0],
            array_map('intval', array_values($this->connection()->fetchAssociative('SELECT storage_bytes, video_seconds FROM workspace_usage') ?: [])),
            'a video that will not come gives its quota back',
        );
    }

    public function testASilentLastTryIsRetired(): void
    {
        $this->connection()->executeStatement("UPDATE media_asset SET attempts = 3, updated_at = '2000-01-01 00:00:00'");
        self::assertSame(1, $this->service(MediaJobs::class)->retire());
        self::assertSame('failed', $this->connection()->fetchOne('SELECT status FROM media_asset'));
    }

    private function worker(string $path, array $body = [], ?string $token = null): ResponseInterface
    {
        return $this->request('POST', "/api/media-worker$path", null, $body === [] ? '{}' : $body, ['Authorization' => 'Bearer ' . ($token ?? $this->token)]);
    }
}
