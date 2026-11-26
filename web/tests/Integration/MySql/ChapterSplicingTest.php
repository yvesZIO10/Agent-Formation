<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\MediaJobs;
use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;

/**
 * Lot 8, PR 2 : incremental chapter splicing in MediaJobs.
 * The worker receives the untouched base master + partial re-recorded chapter(s),
 * uploads the spliced master and HLS, and transitions the replay to `ready_for_validation`
 * without altering the published video.
 */
final class ChapterSplicingTest extends AgentTestCase
{
    private string $token;
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = trim((string) ($_ENV['MEDIA_WORKER_TOKEN'] ?? getenv('MEDIA_WORKER_TOKEN')));
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    /** @return array{request:string,asset:string,agent:string} */
    private function publishedTutorial(): array
    {
        $agent = $this->paired()['token'];
        $video = $this->readyVideo(agent: $agent);
        // Drain pending guide render job on the base video so /jobs/next picks up the candidate next.
        $this->connection()->executeStatement(
            "UPDATE media_asset SET render = 'ready' WHERE id = UNHEX(?)",
            [str_replace('-', '', $video['asset'])],
        );
        $runHex = (string) $this->connection()->fetchOne(
            "SELECT LOWER(HEX(id)) FROM agent_run WHERE training_request_id = UNHEX(?) AND kind = 'recording' ORDER BY started_at DESC LIMIT 1",
            [str_replace('-', '', $video['request'])],
        );
        $runId = sprintf('%s-%s-%s-%s-%s', substr($runHex, 0, 8), substr($runHex, 8, 4), substr($runHex, 12, 4), substr($runHex, 16, 4), substr($runHex, 20, 12));
        self::assertSame(200, $this->agent('PATCH', "/api/agent/runs/$runId", $agent, ['status' => 'succeeded'])->getStatusCode());

        return $video + ['agent' => $agent];
    }

    public function testSpliceChaptersJobHandsBothSourcesAndTransitionsToReadyForValidation(): void
    {
        $pub = $this->publishedTutorial();
        $agent = $pub['agent'];

        // Start a direct chapter replay for step 2 only.
        $replayResp = $this->request('POST', "$this->base/replays", $this->c->creator, [
            'request_id' => $pub['request'],
            'mode' => 'chapters',
            'steps' => [2],
            'target_version' => '2026.5',
        ]);
        self::assertSame(201, $replayResp->getStatusCode(), (string) $replayResp->getBody());
        $replayId = $this->json($replayResp)['data']['id'];

        $recRun = $this->json($this->agent('POST', '/api/agent/runs', $agent, ['request_id' => $pub['request']]))['id'];
        $patchBytes = 'patch-chapter-2';
        $upload = $this->json($this->agent('POST', "/api/agent/runs/$recRun/video", $agent, [
            'size' => strlen($patchBytes),
            'sha256' => hash('sha256', $patchBytes),
            'duration_ms' => 6500,
            'chapters' => [['step' => 2, 'start_ms' => 0, 'end_ms' => 6500, 'click_ms' => 2100]],
        ]));
        $candidateId = $upload['asset_id'];
        $http = new Client();
        $http->put($upload['parts'][0]['url'], ['body' => $patchBytes]);
        self::assertSame(200, $this->agent('POST', "/api/agent/runs/$recRun/video/complete", $agent)->getStatusCode());
        self::assertSame(200, $this->agent('PATCH', "/api/agent/runs/$recRun", $agent, ['status' => 'succeeded'])->getStatusCode());

        // Worker polls /jobs/next and receives `kind = splice_chapters` with base + patch sources.
        $jobResp = $this->worker('/jobs/next');
        self::assertSame(200, $jobResp->getStatusCode(), (string) $jobResp->getBody());
        $job = $this->json($jobResp);
        self::assertSame('splice_chapters', $job['kind']);
        self::assertSame($candidateId, $job['id']);
        self::assertSame('source', (string) $http->get($job['base_source_url'])->getBody());
        self::assertSame($patchBytes, (string) $http->get($job['patch_source_url'])->getBody());
        self::assertCount(2, $job['base_chapters']);
        self::assertSame([2], array_column($job['patch_chapters'], 'step'));
        self::assertNotEmpty($job['merged_source_upload_url']);

        // Worker writes back spliced master + HLS + completes job with recalculated chapters.
        $mergedBytes = 'spliced-full-master-video';
        $http->put($job['merged_source_upload_url'], ['body' => $mergedBytes]);

        $urls = $this->json($this->worker("/jobs/$candidateId/uploads", ['files' => ['720p.m3u8', 'poster.jpg']]))['urls'];
        $http->put($urls['720p.m3u8'], ['body' => "#EXTM3U\n#EXT-X-ENDLIST\n"]);
        $http->put($urls['poster.jpg'], ['body' => 'jpeg']);

        $complete = $this->worker("/jobs/$candidateId/complete", [
            'duration_ms' => 10_500,
            'renditions' => [['playlist' => '720p.m3u8', 'height' => 720, 'width' => 1280, 'bandwidth' => 900_000]],
            'poster' => 'poster.jpg',
            'thumbnails' => [],
            'key' => base64_encode(random_bytes(16)),
            'chapters' => [
                ['step' => 1, 'start_ms' => 0, 'end_ms' => 4000],
                ['step' => 2, 'start_ms' => 4000, 'end_ms' => 10_500, 'click_ms' => 6100],
            ],
            'merged_size' => strlen($mergedBytes),
            'merged_sha256' => hash('sha256', $mergedBytes),
        ]);
        self::assertSame(200, $complete->getStatusCode(), (string) $complete->getBody());

        // Replay is now `ready_for_validation`; candidate is READY + still `pending_validation`.
        $replay = $this->json($this->request('GET', "$this->base/replays/$replayId", $this->c->creator))['data'];
        self::assertSame('ready_for_validation', $replay['status']);
        self::assertSame('ready', $replay['candidate_status']);

        $row = $this->connection()->fetchAssociative(
            'SELECT status, review_status, duration_ms, size, sha256, software_version FROM media_asset WHERE id = UNHEX(?)',
            [str_replace('-', '', $candidateId)],
        );
        self::assertSame('ready', $row['status']);
        self::assertSame('pending_validation', $row['review_status']);
        self::assertSame(10_500, (int) $row['duration_ms']);
        self::assertSame(strlen($mergedBytes), (int) $row['size']);
        self::assertSame(hash('sha256', $mergedBytes), $row['sha256']);
        self::assertSame('2026.5', $row['software_version']);

        // Library STILL exposes the untouched base asset (9000 ms) with freshness = pending_validation!
        $lib = $this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'];
        self::assertSame($pub['asset'], $lib[0]['video_id']);
        self::assertSame(9000, $lib[0]['duration_ms']);
        self::assertSame('pending_validation', $lib[0]['freshness']);
    }

    public function testPermanentSpliceFailureMarksLinkedReplayFailed(): void
    {
        $pub = $this->publishedTutorial();
        $agent = $pub['agent'];

        $replayId = $this->json($this->request('POST', "$this->base/replays", $this->c->creator, [
            'request_id' => $pub['request'],
            'mode' => 'chapters',
            'steps' => [2],
        ]))['data']['id'];
        $recRun = $this->json($this->agent('POST', '/api/agent/runs', $agent, ['request_id' => $pub['request']]))['id'];
        $patchBytes = 'bad-patch';
        $upload = $this->json($this->agent('POST', "/api/agent/runs/$recRun/video", $agent, [
            'size' => strlen($patchBytes),
            'sha256' => hash('sha256', $patchBytes),
            'duration_ms' => 3000,
            'chapters' => [['step' => 2, 'start_ms' => 0, 'end_ms' => 3000]],
        ]));
        $candidateId = $upload['asset_id'];
        (new Client())->put($upload['parts'][0]['url'], ['body' => $patchBytes]);
        $this->agent('POST', "/api/agent/runs/$recRun/video/complete", $agent);
        $this->agent('PATCH', "/api/agent/runs/$recRun", $agent, ['status' => 'succeeded']);

        for ($try = 1; $try <= MediaJobs::MAX_ATTEMPTS; $try++) {
            self::assertSame(200, $this->worker('/jobs/next')->getStatusCode());
            $this->worker("/jobs/$candidateId/fail", ['reason' => 'ffmpeg splice error']);
        }

        $replay = $this->json($this->request('GET', "$this->base/replays/$replayId", $this->c->creator))['data'];
        self::assertSame('failed', $replay['status']);
        self::assertSame('ffmpeg splice error', $replay['failure_reason']);
    }

    private function worker(string $path, array $body = []): ResponseInterface
    {
        return $this->request(
            'POST',
            "/api/media-worker$path",
            null,
            $body === [] ? '{}' : $body,
            ['Authorization' => "Bearer {$this->token}"],
        );
    }
}
