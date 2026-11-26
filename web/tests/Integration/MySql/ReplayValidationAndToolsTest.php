<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Conversation\Application\ConversationToolbox;
use Conversation\Domain\Entities\ConversationEntity;
use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;

/**
 * Lot 8, PR 3 : Before/After comparison, atomic creator validation swapping published courses,
 * Qdrant re-index invalidation, optional learner notification, 1-click rollback, rejection,
 * and Chat tools (`check_software_updates`, `get_replay_diff`, `start_chapter_replay`).
 */
final class ReplayValidationAndToolsTest extends AgentTestCase
{
    private string $token;
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = trim((string) ($_ENV['MEDIA_WORKER_TOKEN'] ?? getenv('MEDIA_WORKER_TOKEN')));
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    /** @return array{request:string,asset:string,course:string,lesson:string,agent:string,software:string} */
    private function publishedCourseWithTutorial(): array
    {
        $agent = $this->paired()['token'];
        $video = $this->readyVideo(agent: $agent);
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

        $tut = $this->json($this->request('PATCH', "$this->base/library/{$video['request']}", $this->c->creator, ['title' => 'Facture Excel']))['data'];
        $softwareId = $tut['software']['id'];

        // Build & publish a course containing this tutorial, and enroll the learner.
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Formation Excel Compta']))['data'];
        $courseId = $course['id'];
        $sectionId = $course['sections'][0]['id'];
        $added = $this->request('POST', "$this->base/courses/$courseId/sections/$sectionId/lessons", $this->c->creator, [
            'type' => 'tutorial', 'request_id' => $video['request'],
        ]);
        self::assertSame(201, $added->getStatusCode(), (string) $added->getBody());
        $lessonId = $this->json($added)['data']['sections'][0]['lessons'][0]['id'];
        self::assertSame(200, $this->request('PATCH', "$this->base/courses/$courseId", $this->c->creator, ['status' => 'published'])->getStatusCode());

        // Enroll learner so they can follow the course and receive update notifications.
        $enroll = $this->request('POST', "$this->base/catalogue/$courseId/enrollment", $this->c->learner);
        self::assertSame(200, $enroll->getStatusCode(), (string) $enroll->getBody());

        // Seed a fresh `knowledge_course` row so we can verify Qdrant re-indexing invalidation.
        $this->connection()->executeStatement(
            "INSERT INTO knowledge_course (course_id, workspace_id, indexed_at, checked_at) VALUES (UNHEX(?), UNHEX(?), '2026-11-26 10:00:00', '2026-11-26 10:00:00')",
            [str_replace('-', '', $courseId), str_replace('-', '', $this->c->id())],
        );

        return [
            'request' => $video['request'],
            'asset' => $video['asset'],
            'course' => $courseId,
            'lesson' => $lessonId,
            'agent' => $agent,
            'software' => $softwareId,
        ];
    }

    /** @return array{replay_id:string,candidate_id:string} */
    private function prepareReadyCandidate(array $pub, string $version = '2026.9'): array
    {
        $replayId = $this->json($this->request('POST', "$this->base/replays", $this->c->creator, [
            'request_id' => $pub['request'],
            'mode' => 'chapters',
            'steps' => [2],
            'target_version' => $version,
        ]))['data']['id'];

        $recRun = $this->json($this->agent('POST', '/api/agent/runs', $pub['agent'], ['request_id' => $pub['request']]))['id'];
        $patch = 'new-chap-2';
        $upload = $this->json($this->agent('POST', "/api/agent/runs/$recRun/video", $pub['agent'], [
            'size' => strlen($patch), 'sha256' => hash('sha256', $patch), 'duration_ms' => 5500,
            'chapters' => [['step' => 2, 'start_ms' => 0, 'end_ms' => 5500]],
        ]));
        $candidateId = $upload['asset_id'];
        $http = new Client();
        $http->put($upload['parts'][0]['url'], ['body' => $patch]);
        self::assertSame(200, $this->agent('POST', "/api/agent/runs/$recRun/video/complete", $pub['agent'])->getStatusCode());
        self::assertSame(200, $this->agent('PATCH', "/api/agent/runs/$recRun", $pub['agent'], ['status' => 'succeeded'])->getStatusCode());

        $job = $this->json($this->worker('/jobs/next'));
        self::assertSame('splice_chapters', $job['kind']);
        $merged = 'spliced-master-v2';
        $http->put($job['merged_source_upload_url'], ['body' => $merged]);
        $urls = $this->json($this->worker("/jobs/$candidateId/uploads", ['files' => ['720p.m3u8', 'poster.jpg']]))['urls'];
        $http->put($urls['720p.m3u8'], ['body' => "#EXTM3U\n#EXT-X-ENDLIST\n"]);
        $http->put($urls['poster.jpg'], ['body' => 'jpeg']);

        $done = $this->worker("/jobs/$candidateId/complete", [
            'duration_ms' => 9500,
            'renditions' => [['playlist' => '720p.m3u8', 'height' => 720, 'width' => 1280, 'bandwidth' => 900_000]],
            'poster' => 'poster.jpg',
            'thumbnails' => [],
            'key' => base64_encode(random_bytes(16)),
            'chapters' => [
                ['step' => 1, 'start_ms' => 0, 'end_ms' => 4000],
                ['step' => 2, 'start_ms' => 4000, 'end_ms' => 9500],
            ],
            'merged_size' => strlen($merged),
            'merged_sha256' => hash('sha256', $merged),
        ]);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());

        return ['replay_id' => $replayId, 'candidate_id' => $candidateId];
    }

    public function testCompareAtomicValidateNotifyReindexAndRollback(): void
    {
        $pub = $this->publishedCourseWithTutorial();
        $ready = $this->prepareReadyCandidate($pub, '2026.9');
        $replayId = $ready['replay_id'];
        $candidateId = $ready['candidate_id'];

        // 1. Before validation: learner sees original asset (200), NEVER the candidate (404).
        self::assertSame(200, $this->request('GET', "$this->base/media/{$pub['asset']}", $this->c->learner)->getStatusCode());
        self::assertSame(404, $this->request('GET', "$this->base/media/$candidateId", $this->c->learner)->getStatusCode());

        // 2. Compare endpoint shows impacted published course & per-chapter diff.
        $cmpResp = $this->request('GET', "$this->base/replays/$replayId/compare", $this->c->creator);
        self::assertSame(200, $cmpResp->getStatusCode(), (string) $cmpResp->getBody());
        $cmp = $this->json($cmpResp)['data'];
        self::assertSame('ready_for_validation', $cmp['replay']['status']);
        self::assertCount(1, $cmp['impacted_courses']);
        self::assertSame($pub['course'], $cmp['impacted_courses'][0]['id']);
        self::assertCount(2, $cmp['chapter_comparisons']);
        self::assertFalse($cmp['chapter_comparisons'][0]['changed']);
        self::assertTrue($cmp['chapter_comparisons'][1]['changed']);

        // 3. Creator validates -> atomic swap + archive old + Qdrant re-index flag + learner notification!
        $valResp = $this->request('POST', "$this->base/replays/$replayId/validate", $this->c->creator, ['notify_learners' => true]);
        self::assertSame(200, $valResp->getStatusCode(), (string) $valResp->getBody());
        $val = $this->json($valResp)['data'];
        self::assertSame('validated', $val['replay']['status']);
        self::assertSame(1, $val['swapped_lessons']);
        self::assertSame([$pub['course']], $val['updated_courses']);
        self::assertSame(1, $val['notified_learners']);

        // Learner now accesses NEW video (200) and gets 404 on archived old video!
        self::assertSame(200, $this->request('GET', "$this->base/media/$candidateId", $this->c->learner)->getStatusCode());
        self::assertSame(404, $this->request('GET', "$this->base/media/{$pub['asset']}", $this->c->learner)->getStatusCode());

        // Library now points to candidate asset with software_version = 2026.9.
        $lib = $this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'];
        self::assertSame($candidateId, $lib[0]['video_id']);
        self::assertSame('2026.9', $lib[0]['software_version']);

        // Qdrant re-indexing was invalidated for the updated course.
        $indexedAt = (string) $this->connection()->fetchOne(
            'SELECT indexed_at FROM knowledge_course WHERE course_id = UNHEX(?)',
            [str_replace('-', '', $pub['course'])],
        );
        self::assertSame('2000-01-01 00:00:00', $indexedAt);

        // Learner received an in-app update notification.
        $notifs = $this->json($this->request('GET', "$this->base/notifications", $this->c->learner))['data'];
        self::assertSame('course_updated', $notifs[0]['kind']);

        // 4. 1-click rollback restores the original video atomically!
        $rbResp = $this->request('POST', "$this->base/replays/$replayId/rollback", $this->c->creator);
        self::assertSame(200, $rbResp->getStatusCode(), (string) $rbResp->getBody());
        self::assertSame(1, $this->json($rbResp)['data']['swapped_lessons']);
        self::assertSame(200, $this->request('GET', "$this->base/media/{$pub['asset']}", $this->c->learner)->getStatusCode());
        self::assertSame(404, $this->request('GET', "$this->base/media/$candidateId", $this->c->learner)->getStatusCode());
    }

    public function testRejectLeavesPublishedCourseUntouchedAndToolsWorkInConversation(): void
    {
        $pub = $this->publishedCourseWithTutorial();
        $ready = $this->prepareReadyCandidate($pub, '2026.10');

        // Reject leaves original video intact in published course.
        $rej = $this->request('POST', "$this->base/replays/{$ready['replay_id']}/reject", $this->c->creator, ['reason' => 'Capture floue']);
        self::assertSame(200, $rej->getStatusCode(), (string) $rej->getBody());
        self::assertSame('rejected', $this->json($rej)['data']['status']);
        self::assertSame(200, $this->request('GET', "$this->base/media/{$pub['asset']}", $this->c->learner)->getStatusCode());

        // Test Chat/Voice tools (`check_software_updates`, `start_chapter_replay`, `get_replay_diff`) over the real HTTP route!
        $convResp = $this->request('POST', "$this->base/conversations", $this->c->creator, ['title' => 'Maintenance Excel']);
        self::assertSame(201, $convResp->getStatusCode(), (string) $convResp->getBody());
        $cid = $this->json($convResp)['id'];

        $callTool = function (string $name, array $args) use ($cid): array {
            $resp = $this->request('POST', "$this->base/conversations/$cid/voice/tools", $this->c->creator, [
                'call_id' => 'call_' . bin2hex(random_bytes(4)),
                'name' => $name,
                'arguments' => json_encode($args, JSON_THROW_ON_ERROR),
            ]);
            self::assertSame(200, $resp->getStatusCode(), (string) $resp->getBody());

            return json_decode((string) $this->json($resp)['output'], true, 512, JSON_THROW_ON_ERROR);
        };

        // 1. Check software updates + bump version + launch checks.
        $checkOut = $callTool('check_software_updates', [
            'software_id' => $pub['software'],
            'new_version' => '2026.11',
            'launch_check' => true,
        ]);
        self::assertSame(1, $checkOut['queued_checks'], json_encode($checkOut) ?: '');
        $replayId = $checkOut['replays'][0]['id'];

        // 2. Read diff & impacted courses via `get_replay_diff`.
        $diffOut = $callTool('get_replay_diff', ['replay_id' => $replayId]);
        self::assertSame($pub['course'], $diffOut['impacted_courses'][0]['id'], json_encode($diffOut) ?: '');

        // 3. Cancel first replay, then trigger direct chapter replay via `start_chapter_replay`.
        self::assertSame(200, $this->request('POST', "$this->base/replays/$replayId/cancel", $this->c->creator)->getStatusCode());
        $startOut = $callTool('start_chapter_replay', [
            'request_id' => $pub['request'],
            'steps' => [2],
            'target_version' => '2026.11',
        ]);
        self::assertSame('recording_queued', $startOut['replay']['status'], json_encode($startOut) ?: '');
        self::assertSame([2], $startOut['replay']['changed_steps']);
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
