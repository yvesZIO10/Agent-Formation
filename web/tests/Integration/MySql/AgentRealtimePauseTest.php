<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

/**
 * Lot 11, PR 11.4: Real-time SSE stream for paired workstations (`/api/agent/stream`)
 * and C18 pause/resume (`needs_code` / `needs_decision`) with strict multi-tenant
 * workspace isolation and exact step resumption.
 */
final class AgentRealtimePauseTest extends AgentTestCase
{
    public function testStreamDeliversQueuedRequestAndIsolatesWorkspaces(): void
    {
        $wsA = $this->paired(name: 'Poste Alpha');

        // Empty stream returns 200 text/event-stream with empty body when wait=0.
        $empty = $this->agent('GET', '/api/agent/stream?wait=0', $wsA['token']);
        self::assertSame(200, $empty->getStatusCode());
        self::assertStringContainsString('text/event-stream', $empty->getHeaderLine('Content-Type'));
        self::assertSame('', trim((string) $empty->getBody()));

        // Another company queues a request: Workstation A must NEVER see it.
        $other = $this->company('other-stream-co');
        $otherReq = $this->request('POST', "/api/workspaces/{$other->id()}/training-requests", $other->creator, [
            'prompt' => 'Secret ERP flow',
            'software' => 'web',
            'url' => 'https://erp.other.test',
        ]);
        self::assertSame(201, $otherReq->getStatusCode(), (string) $otherReq->getBody());

        $stillEmpty = $this->agent('GET', '/api/agent/stream?wait=0', $wsA['token']);
        self::assertSame('', trim((string) $stillEmpty->getBody()), 'Cross-tenant request must never leak on SSE');

        // Company A queues its own request: Workstation A receives `event: request`.
        $reqA = $this->trainingRequest();
        $res = $this->agent('GET', '/api/agent/stream?wait=0', $wsA['token']);
        self::assertSame(200, $res->getStatusCode());
        $body = (string) $res->getBody();
        self::assertStringContainsString("event: request\n", $body);
        self::assertStringContainsString($reqA, $body);
    }

    public function testNeedsCodePauseResumeLifecycleAndCrossTenantIsolation(): void
    {
        $wsA = $this->paired(name: 'Poste C18 Code');
        $reqA = $this->trainingRequest();

        $started = $this->agent('POST', '/api/agent/runs', $wsA['token'], ['request_id' => $reqA]);
        self::assertSame(201, $started->getStatusCode(), (string) $started->getBody());
        $runId = (string) $this->json($started)['id'];

        // 1. Agent pauses at step 3 waiting for an OTP code.
        $paused = $this->agent('POST', "/api/agent/runs/{$runId}/pause", $wsA['token'], [
            'kind' => 'needs_code',
            'prompt' => 'Le portail demande un code SMS à 6 chiffres.',
            'step_index' => 3,
            'step_label' => 'Validation 2FA',
        ]);
        self::assertSame(200, $paused->getStatusCode(), (string) $paused->getBody());
        $pausedBody = $this->json($paused);
        self::assertSame('needs_code', $pausedBody['status']);
        self::assertSame(3, $pausedBody['pause']['step_index']);
        self::assertSame('Validation 2FA', $pausedBody['pause']['step_label']);

        // 2. Workspace listing shows the pause details without exposing any response.
        $list = $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/training-requests", $this->c->creator));
        $row = array_values(array_filter($list['data'], static fn(array $r): bool => $r['id'] === $reqA))[0] ?? null;
        self::assertNotNull($row);
        self::assertSame('needs_code', $row['status']);
        self::assertSame(3, $row['pause']['step_index']);
        self::assertArrayNotHasKey('response', $row['pause']);

        // 3. Cross-tenant attack: another workspace's user cannot resume Company A's paused request.
        $other = $this->company('intruder-c18');
        $cross1 = $this->request('POST', "/api/workspaces/{$other->id()}/training-requests/{$reqA}/resume", $other->creator, [
            'action' => 'resume',
            'response' => '999999',
        ]);
        self::assertSame(404, $cross1->getStatusCode());

        $cross2 = $this->request('POST', "/api/workspaces/{$this->c->id()}/training-requests/{$reqA}/resume", $other->creator, [
            'action' => 'resume',
            'response' => '999999',
        ]);
        self::assertContains($cross2->getStatusCode(), [403, 404]);

        // 4. Creator resumes with the verification code.
        $resumed = $this->request('POST', "/api/workspaces/{$this->c->id()}/training-requests/{$reqA}/resume", $this->c->creator, [
            'action' => 'resume',
            'response' => '482910',
        ]);
        self::assertSame(200, $resumed->getStatusCode(), (string) $resumed->getBody());
        self::assertSame('exploring', $this->json($resumed)['status']);

        // 5. SSE stream delivers `event: resume` ONCE with the exact step_index = 3 and code.
        $stream = $this->agent('GET', "/api/agent/stream?wait=0&run_id={$runId}", $wsA['token']);
        self::assertSame(200, $stream->getStatusCode());
        $sse = (string) $stream->getBody();
        self::assertStringContainsString("event: resume\n", $sse);
        self::assertStringContainsString('"response":"482910"', $sse);
        self::assertStringContainsString('"resume_from_step":3', $sse);

        // 6. One-shot delivery: a 2nd SSE call MUST NOT re-emit the resume event or 2FA code.
        $streamAgain = $this->agent('GET', "/api/agent/stream?wait=0&run_id={$runId}", $wsA['token']);
        self::assertSame(200, $streamAgain->getStatusCode());
        self::assertSame('', trim((string) $streamAgain->getBody()), 'Resume event must be consumed once');

        // 7. Fallback polling endpoint `GET /api/agent/runs/{id}/pause` also delivers one-shot on a 2nd pause.
        $paused2 = $this->agent('POST', "/api/agent/runs/{$runId}/pause", $wsA['token'], [
            'kind' => 'needs_code',
            'prompt' => 'Second code requis',
            'step_index' => 4,
            'step_label' => 'Confirmation',
        ]);
        self::assertSame(200, $paused2->getStatusCode());
        self::assertSame(200, $this->request('POST', "/api/workspaces/{$this->c->id()}/training-requests/{$reqA}/resume", $this->c->creator, [
            'action' => 'resume',
            'response' => '777888',
        ])->getStatusCode());

        $poll = $this->json($this->agent('GET', "/api/agent/runs/{$runId}/pause", $wsA['token']));
        self::assertSame('resumed', $poll['state']);
        self::assertSame('777888', $poll['response']);
        self::assertSame(4, $poll['resume_from_step']);

        // 2nd poll sees running (response wiped from DB).
        $poll2 = $this->json($this->agent('GET', "/api/agent/runs/{$runId}/pause", $wsA['token']));
        self::assertSame('running', $poll2['state']);
        self::assertArrayNotHasKey('response', $poll2);
    }

    public function testNeedsDecisionPauseCanBeCancelledByCreator(): void
    {
        $wsA = $this->paired(name: 'Poste C18 Decision');
        $reqA = $this->trainingRequest();

        $runId = (string) $this->json($this->agent('POST', '/api/agent/runs', $wsA['token'], ['request_id' => $reqA]))['id'];

        $paused = $this->agent('POST', "/api/agent/runs/{$runId}/pause", $wsA['token'], [
            'kind' => 'needs_decision',
            'prompt' => 'Deux comptes administrateur détectés : lequel utiliser ?',
            'step_index' => 2,
            'step_label' => 'Choix du profil',
            'options' => ['Compte Compta', 'Compte Direction'],
        ]);
        self::assertSame(200, $paused->getStatusCode(), (string) $paused->getBody());
        self::assertSame(['Compte Compta', 'Compte Direction'], $this->json($paused)['pause']['options']);

        $cancelled = $this->request('POST', "/api/workspaces/{$this->c->id()}/training-requests/{$reqA}/resume", $this->c->creator, [
            'action' => 'cancel',
            'reason' => 'Changement de compte prévu demain',
        ]);
        self::assertSame(200, $cancelled->getStatusCode(), (string) $cancelled->getBody());
        self::assertSame('failed', $this->json($cancelled)['status']);

        $poll = $this->json($this->agent('GET', "/api/agent/runs/{$runId}/pause", $wsA['token']));
        self::assertSame('cancelled', $poll['state']);
    }
}
