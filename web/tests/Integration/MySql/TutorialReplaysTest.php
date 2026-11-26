<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

/**
 * Lot 8, PR 1 : software versioning, chapter-level diff detection, selective chapter
 * re-recording, and strict isolation of unvalidated replay candidates from published
 * courses, learners, and other companies.
 */
final class TutorialReplaysTest extends AgentTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    /** @return array{request:string,asset:string} */
    private function completedVideo(string $agent): array
    {
        $video = $this->readyVideo(agent: $agent);
        $runHex = (string) $this->connection()->fetchOne(
            "SELECT LOWER(HEX(id)) FROM agent_run WHERE training_request_id = UNHEX(?) AND kind = 'recording' ORDER BY started_at DESC LIMIT 1",
            [str_replace('-', '', $video['request'])],
        );
        $runId = sprintf('%s-%s-%s-%s-%s', substr($runHex, 0, 8), substr($runHex, 8, 4), substr($runHex, 12, 4), substr($runHex, 16, 4), substr($runHex, 20, 12));
        self::assertSame(200, $this->agent('PATCH', "/api/agent/runs/$runId", $agent, ['status' => 'succeeded'])->getStatusCode());

        return $video;
    }

    public function testSoftwareVersionBumpMarksTutorialsOutdatedAndBulkChecksThem(): void
    {
        $agent = $this->paired()['token'];
        $v1 = $this->completedVideo($agent);
        $v2 = $this->completedVideo($agent);

        // File both tutorials so SoftwareEntity("Excel") is linked.
        $t1 = $this->json($this->request('PATCH', "$this->base/library/{$v1['request']}", $this->c->creator, ['title' => 'Facture simple']))['data'];
        $this->request('PATCH', "$this->base/library/{$v2['request']}", $this->c->creator, ['title' => 'Facture avoir']);
        $swId = $t1['software']['id'];

        // Declare a new software version without changing the name.
        $swResp = $this->request('PATCH', "$this->base/software/$swId", $this->c->creator, ['version' => '2026.2']);
        self::assertSame(200, $swResp->getStatusCode(), (string) $swResp->getBody());
        $sw = $this->json($swResp)['data'];
        self::assertSame('Excel', $sw['name']);
        self::assertSame('2026.2', $sw['version']);
        self::assertNotNull($sw['version_updated_at']);
        self::assertSame(2, $sw['outdated_count']);

        // Library exposes freshness = outdated for both tutorials.
        $lib = $this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'];
        self::assertSame(['outdated', 'outdated'], array_column($lib, 'freshness'));

        // Bulk check via software_id queues checks for both tutorials.
        $bulk = $this->request('POST', "$this->base/replays", $this->c->creator, ['software_id' => $swId]);
        self::assertSame(201, $bulk->getStatusCode(), (string) $bulk->getBody());
        $created = $this->json($bulk)['data'];
        self::assertCount(2, $created);
        self::assertSame(['check_queued', 'check_queued'], array_column($created, 'status'));
        self::assertSame(['2026.2', '2026.2'], array_column($created, 'target_version'));

        // Re-running bulk check is idempotent (active replays are skipped).
        $again = $this->request('POST', "$this->base/replays", $this->c->creator, ['software_id' => $swId]);
        self::assertSame(201, $again->getStatusCode());
        self::assertCount(0, $this->json($again)['data']);
    }

    public function testCheckWithZeroChangedChaptersMarksVideoUpToDate(): void
    {
        $agent = $this->paired()['token'];
        $video = $this->completedVideo($agent);
        $tut = $this->json($this->request('PATCH', "$this->base/library/{$video['request']}", $this->c->creator, ['title' => 'Tuto stable']))['data'];
        $swId = $tut['software']['id'];
        $this->request('PATCH', "$this->base/software/$swId", $this->c->creator, ['version' => '2026.3']);

        $created = $this->request('POST', "$this->base/replays", $this->c->creator, ['request_id' => $video['request']]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $replayId = $this->json($created)['data']['id'];

        // Workstation picks up check_queued -> replay_check with baseline payload.
        $next = $this->agent('GET', '/api/agent/requests/next', $agent);
        self::assertSame(200, $next->getStatusCode(), (string) $next->getBody());
        self::assertSame('check_queued', $this->json($next)['status']);

        $runResp = $this->agent('POST', '/api/agent/runs', $agent, ['request_id' => $video['request']]);
        self::assertSame(201, $runResp->getStatusCode(), (string) $runResp->getBody());
        $run = $this->json($runResp);
        self::assertSame('replay_check', $run['kind']);
        self::assertSame('check', $run['request']['replay']['mode']);
        self::assertSame([1, 2], $run['request']['replay']['target_steps']);
        self::assertSame('2026.3', $run['request']['replay']['target_version']);

        // Workstation reports 0 changes.
        $diff = $this->agent('PUT', "/api/agent/runs/{$run['id']}/replay-diff", $agent, [
            'detected_version' => '2026.3',
            'steps' => [
                ['step' => 1, 'status' => 'unchanged', 'change_score' => 0.02],
                ['step' => 2, 'status' => 'unchanged', 'change_score' => 0.04],
            ],
        ]);
        self::assertSame(200, $diff->getStatusCode(), (string) $diff->getBody());
        $diffData = $this->json($diff)['data'];
        self::assertSame('up_to_date', $diffData['status']);
        self::assertSame([], $diffData['changed_steps']);

        // Run finishes -> request returns to completed, freshness is now up_to_date.
        self::assertSame(200, $this->agent('PATCH', "/api/agent/runs/{$run['id']}", $agent, ['status' => 'succeeded'])->getStatusCode());

        $lib = $this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'];
        self::assertSame('up_to_date', $lib[0]['freshness']);
        self::assertSame('2026.3', $lib[0]['software_version']);
        self::assertNull($lib[0]['active_replay']);

        $sw = $this->json($this->request('GET', "$this->base/software", $this->c->creator))['data'][0];
        self::assertSame(0, $sw['outdated_count']);

        $read = $this->json($this->request('GET', "$this->base/replays/$replayId", $this->c->creator))['data'];
        self::assertSame('up_to_date', $read['status']);
    }

    public function testSelectiveChapterReplayCreatesIsolatedCandidateWithoutAffectingPublishedVideo(): void
    {
        $agent = $this->paired()['token'];
        $video = $this->completedVideo($agent);
        $tut = $this->json($this->request('PATCH', "$this->base/library/{$video['request']}", $this->c->creator, ['title' => 'Facture Excel']))['data'];
        $swId = $tut['software']['id'];
        $this->request('PATCH', "$this->base/software/$swId", $this->c->creator, ['version' => '2026.4']);

        // 1. Check run reports chapter 2 changed (score >= 0.15 promotes unchanged -> visual_change).
        $replayId = $this->json($this->request('POST', "$this->base/replays", $this->c->creator, ['request_id' => $video['request']]))['data']['id'];
        $checkRun = $this->json($this->agent('POST', '/api/agent/runs', $agent, ['request_id' => $video['request']]))['id'];

        $diff = $this->agent('PUT', "/api/agent/runs/$checkRun/replay-diff", $agent, [
            'steps' => [
                ['step' => 1, 'status' => 'unchanged', 'change_score' => 0.01],
                ['step' => 2, 'status' => 'unchanged', 'change_score' => 0.38, 'reason' => 'Bouton Client déplacé'],
            ],
        ]);
        self::assertSame(200, $diff->getStatusCode(), (string) $diff->getBody());
        $diffData = $this->json($diff)['data'];
        self::assertSame('diff_ready', $diffData['status']);
        self::assertSame([2], $diffData['changed_steps']);
        self::assertSame('visual_change', $diffData['step_diffs'][1]['status']);

        self::assertSame(200, $this->agent('PATCH', "/api/agent/runs/$checkRun", $agent, ['status' => 'succeeded'])->getStatusCode());

        // 2. Creator queues selective recording of ONLY chapter 2.
        $recQueue = $this->request('POST', "$this->base/replays/$replayId/record", $this->c->creator, []);
        self::assertSame(200, $recQueue->getStatusCode(), (string) $recQueue->getBody());
        self::assertSame('recording_queued', $this->json($recQueue)['data']['status']);

        // Workstation receives replay_chapters targeting ONLY step [2].
        $recRunResp = $this->agent('POST', '/api/agent/runs', $agent, ['request_id' => $video['request']]);
        self::assertSame(201, $recRunResp->getStatusCode(), (string) $recRunResp->getBody());
        $recRun = $this->json($recRunResp);
        self::assertSame('replay_chapters', $recRun['kind']);
        self::assertSame('chapters', $recRun['request']['replay']['mode']);
        self::assertSame([2], $recRun['request']['replay']['target_steps']);

        // Step event with phase = replay_chapters is accepted into audit ledger.
        $ev = $this->agent('POST', "/api/agent/runs/{$recRun['id']}/events", $agent, [
            'events' => [[
                'phase' => 'replay_chapters', 'step' => 2, 'action' => 'type',
                'decision' => 'ok', 'duration_ms' => 1200,
            ]],
        ]);
        self::assertSame(200, $ev->getStatusCode(), (string) $ev->getBody());

        // 3. Workstation uploads ONLY chapter 2 segment (4000ms instead of full 9000ms).
        $uploadResp = $this->agent('POST', "/api/agent/runs/{$recRun['id']}/video", $agent, [
            'size' => 5, 'sha256' => hash('sha256', 'chap2'), 'duration_ms' => 4000,
            'chapters' => [['step' => 2, 'start_ms' => 0, 'end_ms' => 4000]],
        ]);
        self::assertSame(201, $uploadResp->getStatusCode(), (string) $uploadResp->getBody());
        $candidateId = $this->json($uploadResp)['asset_id'];
        self::assertNotSame($video['asset'], $candidateId);

        // Upload part & complete.
        (new \GuzzleHttp\Client())->put($this->json($uploadResp)['parts'][0]['url'], ['body' => 'chap2']);
        self::assertSame(200, $this->agent('POST', "/api/agent/runs/{$recRun['id']}/video/complete", $agent)->getStatusCode());
        self::assertSame(200, $this->agent('PATCH', "/api/agent/runs/{$recRun['id']}", $agent, ['status' => 'succeeded'])->getStatusCode());

        // Candidate is isolated (pending_validation), replay is splicing, library still points to ORIGINAL asset!
        $replay = $this->json($this->request('GET', "$this->base/replays/$replayId", $this->c->creator))['data'];
        self::assertSame('splicing', $replay['status']);
        self::assertSame($candidateId, $replay['candidate_asset_id']);

        $lib = $this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'];
        self::assertSame($video['asset'], $lib[0]['video_id'], 'Published library video MUST stay unchanged until validated');
        self::assertSame('updating', $lib[0]['freshness']);

        // Learner can NEVER access the candidate video (even if somehow ready), while creator CAN preview it.
        $this->connection()->executeStatement(
            "UPDATE media_asset SET status = 'ready' WHERE id = UNHEX(?)",
            [str_replace('-', '', $candidateId)],
        );
        self::assertSame(200, $this->request('GET', "$this->base/media/$candidateId", $this->c->creator)->getStatusCode());
        self::assertSame(404, $this->request('GET', "$this->base/media/$candidateId", $this->c->learner)->getStatusCode());
    }

    public function testTenantIsolationLearnerRefusalAndCancellation(): void
    {
        $agent = $this->paired()['token'];
        $video = $this->completedVideo($agent);

        // Learner cannot list or start replays.
        self::assertSame(403, $this->request('GET', "$this->base/replays", $this->c->learner)->getStatusCode());
        self::assertSame(403, $this->request('POST', "$this->base/replays", $this->c->learner, ['request_id' => $video['request']])->getStatusCode());

        // Direct selective chapter mode works and can be cancelled cleanly before pickup.
        $direct = $this->request('POST', "$this->base/replays", $this->c->creator, [
            'request_id' => $video['request'],
            'mode' => 'chapters',
            'steps' => [2],
            'target_version' => '2026.5',
        ]);
        self::assertSame(201, $direct->getStatusCode(), (string) $direct->getBody());
        $replayId = $this->json($direct)['data']['id'];
        self::assertSame('recording_queued', $this->json($direct)['data']['status']);
        self::assertSame([2], $this->json($direct)['data']['changed_steps']);

        // Another company cannot see or touch this replay.
        $other = $this->company('other-replay');
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$other->id()}/replays/$replayId", $other->creator)->getStatusCode());
        self::assertSame(404, $this->request('POST', "/api/workspaces/{$other->id()}/replays/$replayId/cancel", $other->creator)->getStatusCode());
        self::assertSame([], $this->json($this->request('GET', "/api/workspaces/{$other->id()}/replays", $other->creator))['data']);

        // Cancel returns training_request to completed so workstation gets 204.
        $cancelled = $this->request('POST', "$this->base/replays/$replayId/cancel", $this->c->creator);
        self::assertSame(200, $cancelled->getStatusCode(), (string) $cancelled->getBody());
        self::assertSame('rejected', $this->json($cancelled)['data']['status']);
        self::assertSame(204, $this->agent('GET', '/api/agent/requests/next', $agent)->getStatusCode());
    }
}
