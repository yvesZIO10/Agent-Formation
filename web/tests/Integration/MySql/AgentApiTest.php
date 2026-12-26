<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

/** Pairing, the workstation token and the exchanges, on MySQL. */
final class AgentApiTest extends AgentTestCase
{
    public function testACodeBecomesAWorkstationWhoseTokenIsStoredHashed(): void
    {
        $code = $this->pairingCode();
        self::assertMatchesRegularExpression('/\A[2-9A-HJKMNP-TV-Z]{4}-[2-9A-HJKMNP-TV-Z]{4}\z/', $code);

        $response = $this->request('POST', '/api/agent/pair', null, ['code' => $code]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $answer = $this->json($response);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $answer['token']);
        self::assertSame('Poste compta', $answer['workstation']['name']);
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));

        $row = $this->connection()->fetchAssociative('SELECT token_hash, status FROM workstation');
        self::assertSame(hash('sha256', $answer['token']), $row['token_hash']);
        self::assertSame('active', $row['status']);
        self::assertSame(
            [hash('sha256', str_replace('-', '', $code))],
            $this->connection()->fetchFirstColumn('SELECT code_hash FROM workstation_pairing_code'),
        );

        $listed = $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/workstations", $this->c->owner))['data'];
        self::assertSame([$answer['workstation']['id']], array_column($listed, 'id'));
        self::assertStringNotContainsString($answer['token'], json_encode($listed));
    }

    public function testACodeIsTypedWithoutItsDashAndInLowerCase(): void
    {
        $code = strtolower(str_replace('-', ' ', $this->pairingCode()));

        self::assertSame(201, $this->request('POST', '/api/agent/pair', null, ['code' => $code])->getStatusCode());
    }

    public function testAnExpiredCodeIsRefused(): void
    {
        $code = $this->pairingCode();
        $this->connection()->executeStatement('UPDATE workstation_pairing_code SET expires_at = NOW() - INTERVAL 1 SECOND');

        $response = $this->request('POST', '/api/agent/pair', null, ['code' => $code]);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('pairing_code_invalid', $this->json($response)['code']);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM workstation'));
    }

    public function testACodeLastsTenMinutes(): void
    {
        $this->pairingCode();

        $seconds = (int) $this->connection()->fetchOne('SELECT TIMESTAMPDIFF(SECOND, created_at, expires_at) FROM workstation_pairing_code');

        self::assertSame(600, $seconds);
    }

    public function testACodeWorksOnce(): void
    {
        $code = $this->pairingCode();

        self::assertSame(201, $this->request('POST', '/api/agent/pair', null, ['code' => $code])->getStatusCode());
        $response = $this->request('POST', '/api/agent/pair', null, ['code' => $code]);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM workstation'));
        self::assertSame(['success', 'denied'], $this->audited('agent.pairing.exchanged'));
    }

    public function testAttemptsAreLimitedEvenWithAGoodCode(): void
    {
        $code = $this->pairingCode();
        for ($try = 0; $try < 10; $try++) {
            self::assertSame(404, $this->request('POST', '/api/agent/pair', null, ['code' => 'NOPE-NOPE'])->getStatusCode());
        }

        $response = $this->request('POST', '/api/agent/pair', null, ['code' => $code]);

        self::assertSame(429, $response->getStatusCode());
        self::assertGreaterThan(0, (int) $response->getHeaderLine('Retry-After'));
    }

    public function testALearnerNeitherPairsNorSeesNorRevokes(): void
    {
        $user = $this->c->learner;
        $id = $this->c->id();
        $workstation = $this->paired();

        self::assertSame(403, $this->request('POST', "/api/workspaces/$id/workstations/pairing-codes", $user, ['name' => 'Interdit'])->getStatusCode());
        self::assertSame(403, $this->request('GET', "/api/workspaces/$id/workstations", $user)->getStatusCode());
        self::assertSame(403, $this->request('DELETE', "/api/workspaces/$id/workstations/{$workstation['id']}", $user)->getStatusCode());
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM workstation_pairing_code'));
        self::assertSame('active', $this->connection()->fetchOne('SELECT status FROM workstation'));
    }

    /** Décision du 10/11 : whoever makes tutorials pairs their own PC, sees it, and it is theirs. Revoking stays with who manages. */
    public function testACreatorPairsTheirOwnPcAndSeesOnlyTheirs(): void
    {
        $id = $this->c->id();
        $mine = $this->paired(name: 'Mon PC');
        $this->paired(name: 'PC admin', by: $this->c->admin);

        $list = $this->json($this->request('GET', "/api/workspaces/$id/workstations", $this->c->creator))['data'];
        self::assertSame([$mine['id']], array_column($list, 'id'));
        self::assertSame((string) $this->c->creator->getId(), $list[0]['owner']['id']);
        self::assertCount(2, $this->json($this->request('GET', "/api/workspaces/$id/workstations", $this->c->admin))['data'], 'who manages sees every PC');
        self::assertSame(403, $this->request('DELETE', "/api/workspaces/$id/workstations/{$mine['id']}", $this->c->creator)->getStatusCode());
    }

    public function testThePcOfAColleagueNeitherGetsNorTakesMyRequest(): void
    {
        $colleague = $this->paired(name: 'PC admin', by: $this->c->admin)['token'];
        $id = $this->trainingRequest();

        self::assertSame(204, $this->agent('GET', '/api/agent/requests/next', $colleague)->getStatusCode());
        $response = $this->agent('POST', '/api/agent/runs', $colleague, ['request_id' => $id]);
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('request_not_available', $this->json($response)['code']);
        self::assertSame('submitted', $this->connection()->fetchOne('SELECT status FROM training_request'));

        $mine = $this->paired(name: 'Mon PC')['token'];
        self::assertSame($id, $this->json($this->agent('GET', '/api/agent/requests/next', $mine))['id']);
    }

    /** Paired before the PCs had an owner: it belongs to nobody, so it takes nothing until paired again. */
    public function testAPcWithoutOwnerTakesNothing(): void
    {
        ['token' => $token, 'id' => $workstation] = $this->paired();
        $this->connection()->executeStatement('UPDATE workstation SET user_id = NULL');
        $id = $this->trainingRequest();

        self::assertSame(204, $this->agent('GET', '/api/agent/requests/next', $token)->getStatusCode());
        self::assertSame(409, $this->agent('POST', '/api/agent/runs', $token, ['request_id' => $id])->getStatusCode());
        $list = $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/workstations", $this->c->admin))['data'];
        self::assertSame([$workstation, null], [$list[0]['id'], $list[0]['owner']]);
    }

    public function testTheDepartureOfAPersonRevokesTheirPcs(): void
    {
        ['token' => $token] = $this->paired();
        $run = $this->startRun($token);
        $admin = $this->paired(name: 'PC admin', by: $this->c->admin)['token'];

        $response = $this->request('DELETE', "/api/workspaces/{$this->c->id()}/users/{$this->c->creator->getId()}", $this->c->admin);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        self::assertSame(401, $this->agent('GET', '/api/agent/workstation', $token)->getStatusCode());
        self::assertSame('failed', $this->runRow($run)['status']);
        self::assertSame(200, $this->agent('GET', '/api/agent/workstation', $admin)->getStatusCode(), 'the PCs of the others stay');
    }

    public function testTheOwnerPairsToo(): void
    {
        $response = $this->request('POST', "/api/workspaces/{$this->c->id()}/workstations/pairing-codes", $this->c->owner, ['name' => 'Poste']);

        self::assertSame(201, $response->getStatusCode());
    }

    public function testARevokedTokenIsRefusedAtOnceAndItsRunEnds(): void
    {
        ['token' => $token, 'id' => $id] = $this->paired();
        $run = $this->startRun($token);
        self::assertSame(200, $this->agent('GET', '/api/agent/workstation', $token)->getStatusCode());

        $response = $this->request('DELETE', "/api/workspaces/{$this->c->id()}/workstations/$id", $this->c->admin);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('revoked', $this->json($response)['status']);

        self::assertSame(401, $this->agent('GET', '/api/agent/workstation', $token)->getStatusCode());
        self::assertSame(401, $this->agent('PATCH', "/api/agent/runs/$run", $token, ['status' => 'succeeded'])->getStatusCode());
        self::assertSame('failed', $this->runRow($run)['status']);
        self::assertSame('failed', $this->connection()->fetchOne('SELECT status FROM training_request'));
        self::assertSame(['denied', 'denied'], $this->audited('agent.token.refused'));
        self::assertSame(['success'], $this->audited('agent.workstation.revoked'));
    }

    public function testAnUnknownTokenAndAUserSessionAreRefusedOnTheAgentApi(): void
    {
        self::assertSame(401, $this->agent('GET', '/api/agent/workstation', str_repeat('a', 64))->getStatusCode());
        self::assertSame(401, $this->request('GET', '/api/agent/workstation', null)->getStatusCode());
        self::assertSame(401, $this->request('GET', '/api/agent/workstation', $this->c->owner)->getStatusCode());
    }

    public function testAWorkstationTokenIsNoApiKey(): void
    {
        $token = $this->paired()['token'];

        $response = $this->request('GET', '/api/account', null, [], ['X-Api-Key' => $token]);

        self::assertSame(401, $response->getStatusCode());
    }

    public function testLastActivityFollowsTheAgent(): void
    {
        $token = $this->paired()['token'];
        self::assertNull($this->connection()->fetchOne('SELECT last_seen_at FROM workstation'));

        $this->agent('GET', '/api/agent/workstation', $token);

        self::assertNotNull($this->connection()->fetchOne('SELECT last_seen_at FROM workstation'));
    }

    /** The emergency stop holds the workstations too: what waits is given once it is lifted. */
    public function testStoppedAWorkstationTakesNothingNew(): void
    {
        $token = $this->paired()['token'];
        $id = $this->trainingRequest();
        $this->connection()->executeStatement('UPDATE workspace SET agent_stopped_at = NOW()');
        self::assertSame(204, $this->agent('GET', '/api/agent/requests/next', $token)->getStatusCode());

        $this->connection()->executeStatement('UPDATE workspace SET agent_stopped_at = NULL');
        self::assertSame($id, $this->json($this->agent('GET', '/api/agent/requests/next', $token))['id']);
    }

    public function testNoRequestMeansNoContent(): void
    {
        self::assertSame(204, $this->agent('GET', '/api/agent/requests/next', $this->paired()['token'])->getStatusCode());
    }

    public function testFromTheRequestToTheFinishedRecording(): void
    {
        $token = $this->paired()['token'];
        $requests = "/api/workspaces/{$this->c->id()}/training-requests";
        $id = $this->trainingRequest();

        $next = $this->json($this->agent('GET', '/api/agent/requests/next', $token));
        self::assertSame(
            [$id, 'Saisir une facture', 'excel', null, 'submitted'],
            [$next['id'], $next['prompt'], $next['software'], $next['url'], $next['status']]
        );

        $exploration = $this->json($this->agent('POST', '/api/agent/runs', $token, ['request_id' => $id]));
        self::assertSame(['exploration', 'running'], [$exploration['kind'], $exploration['status']]);
        self::assertSame(204, $this->agent('GET', '/api/agent/requests/next', $token)->getStatusCode());

        $scenario = ['etapes' => [['action' => 'clic', 'cible' => 'Nouvelle facture']]];
        $response = $this->agent('PUT', "/api/agent/runs/{$exploration['id']}/scenario", $token, ['scenario' => $scenario]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('proposed', $this->json($response)['status']);
        self::assertSame(200, $this->agent('PATCH', "/api/agent/runs/{$exploration['id']}", $token, ['status' => 'succeeded'])->getStatusCode());

        // Nothing is recorded until a person decides.
        self::assertSame(204, $this->agent('GET', '/api/agent/requests/next', $token)->getStatusCode());
        self::assertSame(409, $this->agent('POST', '/api/agent/runs', $token, ['request_id' => $id])->getStatusCode());

        $decided = $this->request('PATCH', "$requests/$id", $this->c->creator, ['decision' => 'validated']);
        self::assertSame(200, $decided->getStatusCode(), (string) $decided->getBody());

        // Validating films nothing: the recording waits for its own click.
        self::assertSame(204, $this->agent('GET', '/api/agent/requests/next', $token)->getStatusCode());
        self::assertSame(409, $this->agent('POST', '/api/agent/runs', $token, ['request_id' => $id])->getStatusCode());
        $started = $this->request('PATCH', "$requests/$id", $this->c->creator, ['decision' => 'recording']);
        self::assertSame(200, $started->getStatusCode(), (string) $started->getBody());

        $next = $this->json($this->agent('GET', '/api/agent/requests/next', $token));
        self::assertSame('recording_queued', $next['status']);
        self::assertEquals($scenario, $next['scenario'], 'MySQL does not keep the order of the keys.');

        $recording = $this->json($this->agent('POST', '/api/agent/runs', $token, ['request_id' => $id]));
        self::assertSame('recording', $recording['kind']);
        self::assertEquals($scenario, $recording['request']['scenario']);

        $finished = $this->json($this->agent('PATCH', "/api/agent/runs/{$recording['id']}", $token, ['status' => 'succeeded']));
        self::assertSame('succeeded', $finished['status']);
        self::assertIsInt($finished['duration_seconds']);
        self::assertSame('completed', $this->json($this->request('GET', $requests, $this->c->creator))['data'][0]['status']);
        self::assertSame(409, $this->agent('PATCH', "/api/agent/runs/{$recording['id']}", $token, ['status' => 'failed'])->getStatusCode());

        self::assertSame(['success', 'success'], $this->audited('agent.run.started'));
        self::assertSame(['success', 'success'], $this->audited('agent.run.finished'));
        self::assertSame(['success'], $this->audited('agent.scenario.proposed'));
        self::assertSame(['success'], $this->audited('agent.scenario.decided'));
        self::assertSame(['success'], $this->audited('agent.recording.requested'));
    }

    public function testARejectedScenarioIsNeverRecorded(): void
    {
        $token = $this->paired()['token'];
        $run = $this->startRun($token);
        $id = $this->connection()->fetchOne('SELECT LOWER(INSERT(INSERT(INSERT(INSERT(HEX(id), 9, 0, "-"), 14, 0, "-"), 19, 0, "-"), 24, 0, "-")) FROM training_request');
        $this->agent('PUT', "/api/agent/runs/$run/scenario", $token, ['scenario' => ['etapes' => [1]]]);

        $path = "/api/workspaces/{$this->c->id()}/training-requests/$id";
        self::assertSame(403, $this->request('PATCH', $path, $this->c->learner, ['decision' => 'validated'])->getStatusCode());
        self::assertSame(200, $this->request('PATCH', $path, $this->c->admin, ['decision' => 'rejected'])->getStatusCode());
        self::assertSame(409, $this->request('PATCH', $path, $this->c->admin, ['decision' => 'validated'])->getStatusCode());

        self::assertSame(409, $this->agent('POST', '/api/agent/runs', $token, ['request_id' => $id])->getStatusCode());
    }

    public function testTheSoftwareIsChosenAndTheWebNeedsAnAddress(): void
    {
        $path = "/api/workspaces/{$this->c->id()}/training-requests";
        $ask = fn (array $body) => $this->request('POST', $path, $this->c->creator, ['prompt' => 'Créer une équipe'] + $body);

        self::assertSame(400, $ask([])->getStatusCode(), 'no software');
        self::assertSame(400, $ask(['software' => 'paint'])->getStatusCode());
        self::assertSame(400, $ask(['software' => 'web'])->getStatusCode(), 'no address');
        self::assertSame(400, $ask(['software' => 'web', 'url' => 'file:///C:/Windows'])->getStatusCode());

        $web = $this->json($ask(['software' => 'web', 'url' => 'https://erp.example.test/factures']));
        self::assertSame(['web', 'https://erp.example.test/factures'], [$web['software'], $web['url']]);
        $word = $this->json($ask(['software' => 'word', 'url' => 'https://ignoree.example.test']));
        self::assertSame(['word', null], [$word['software'], $word['url']], 'an address only for the web');

        // Any other software, named freely: no closed list (10/11).
        self::assertSame(400, $ask(['software' => 'application'])->getStatusCode(), 'no name');
        self::assertSame(400, $ask(['software' => 'application', 'application' => str_repeat('x', 256)])->getStatusCode());
        $sage = $this->json($ask(['software' => 'application', 'application' => 'Sage 100 Comptabilité']));
        self::assertSame(['application', 'Sage 100 Comptabilité', null], [$sage['software'], $sage['application'], $sage['url']]);
        self::assertNull($word['application'], 'a name only for another software');

        $next = $this->json($this->agent('GET', '/api/agent/requests/next', $this->paired()['token']));
        self::assertSame(['web', null], [$next['software'], $next['application']], 'the oldest first, and the agent reads the field');
    }

    public function testALearnerAsksForNothing(): void
    {
        $path = "/api/workspaces/{$this->c->id()}/training-requests";

        self::assertSame(403, $this->request('GET', $path, $this->c->learner)->getStatusCode());
        self::assertSame(403, $this->request('POST', $path, $this->c->learner, ['prompt' => 'Interdit'])->getStatusCode());
    }

    public function testTwoWorkstationsCannotTakeTheSameRequest(): void
    {
        $first = $this->paired(name: 'Un')['token'];
        $second = $this->paired(name: 'Deux')['token'];
        $id = $this->trainingRequest();

        self::assertSame(201, $this->agent('POST', '/api/agent/runs', $first, ['request_id' => $id])->getStatusCode());
        $response = $this->agent('POST', '/api/agent/runs', $second, ['request_id' => $id]);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('request_not_available', $this->json($response)['code']);
    }

    /** « Reporter » on the workstation: nothing was done, the request waits again for a PC of its author, never another's. */
    public function testAPostponedRunPutsTheRequestBackInTheQueue(): void
    {
        $first = $this->paired(name: 'Un')['token'];
        $second = $this->paired(name: 'Deux')['token'];
        $colleague = $this->paired(name: 'PC admin', by: $this->c->admin)['token'];
        $id = $this->trainingRequest();
        $run = $this->json($this->agent('POST', '/api/agent/runs', $first, ['request_id' => $id]))['id'];

        $response = $this->agent('PATCH', "/api/agent/runs/$run", $first, ['status' => 'postponed', 'reason' => 'Reportée sur le poste.']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['postponed', 'submitted'], [$this->runRow($run)['status'], $this->connection()->fetchOne('SELECT status FROM training_request')]);
        self::assertNull($this->connection()->fetchOne('SELECT failure_reason FROM training_request'), 'postponed is no failure');

        self::assertSame(204, $this->agent('GET', '/api/agent/requests/next', $colleague)->getStatusCode(), 'never the PC of a colleague');
        self::assertSame($id, $this->json($this->agent('GET', '/api/agent/requests/next', $second))['id']);
        self::assertSame(201, $this->agent('POST', '/api/agent/runs', $second, ['request_id' => $id])->getStatusCode(), 'another PC of its author takes it');
        self::assertSame(409, $this->agent('PATCH', "/api/agent/runs/$run", $first, ['status' => 'succeeded'])->getStatusCode(), 'the postponed run is over');
    }

    public function testAWorkstationCannotTouchTheRunOfAnother(): void
    {
        $first = $this->paired(name: 'Un')['token'];
        $second = $this->paired(name: 'Deux')['token'];
        $run = $this->startRun($first);

        self::assertSame(404, $this->agent('PATCH', "/api/agent/runs/$run", $second, ['status' => 'failed'])->getStatusCode());
        self::assertSame('running', $this->runRow($run)['status']);
    }

    public function testAnExplorationThatProposedNothingFails(): void
    {
        $token = $this->paired()['token'];
        $run = $this->startRun($token);

        $this->agent('PATCH', "/api/agent/runs/$run", $token, ['status' => 'stopped']);

        self::assertSame('failed', $this->connection()->fetchOne('SELECT status FROM training_request'));
    }

    public function testTheReasonOfAFailureReachesThePersonWhoAsked(): void
    {
        $token = $this->paired()['token'];
        $run = $this->startRun($token);
        $path = "/api/agent/runs/$run";

        $long = ['status' => 'failed', 'reason' => str_repeat('x', 501)];
        self::assertSame(400, $this->agent('PATCH', $path, $token, $long)->getStatusCode());
        $this->agent('PATCH', $path, $token, ['status' => 'failed', 'reason' => 'Word ne s’ouvre pas.']);

        $requests = $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/training-requests", $this->c->creator));
        self::assertSame('Word ne s’ouvre pas.', $requests['data'][0]['failure_reason']);
    }

    public function testARunCannotStateItsCost(): void
    {
        $token = $this->paired()['token'];
        $run = $this->startRun($token);

        $this->agent('PATCH', "/api/agent/runs/$run", $token, ['status' => 'succeeded', 'cost_micro_usd' => 1, 'input_tokens' => 1]);

        self::assertSame(0, (int) $this->runRow($run)['cost_micro_usd']);
        self::assertSame(0, (int) $this->runRow($run)['input_tokens']);
    }

    public function testEachGestureGoesToTheSignedLedgerAndNothingElse(): void
    {
        $token = $this->paired()['token'];
        $run = $this->startRun($token);
        $path = "/api/agent/runs/$run/events";
        $sha = hash('sha256', 'écran');
        $event = fn (array $over = []) => $over + [
            'phase' => 'exploration', 'step' => 1, 'action' => 'left_click', 'decision' => 'garde : permis',
            'reason' => 'Bouton Gras', 'duration_ms' => 812, 'screenshot_sha256' => $sha,
        ];

        self::assertSame(400, $this->agent('POST', $path, $token, ['events' => array_fill(0, 101, $event())])->getStatusCode());
        self::assertSame(400, $this->agent('POST', $path, $token, ['events' => [$event(['screenshot_sha256' => 'png'])]])->getStatusCode());
        self::assertSame(400, $this->agent('POST', $path, $token, ['events' => [$event(['phase' => 'ailleurs'])]])->getStatusCode());
        self::assertSame([], $this->audited('agent.step'), 'a refused batch writes nothing');

        $sent = $this->agent('POST', $path, $token, ['events' => [$event(), $event(['step' => 2, 'action' => 'key', 'screenshot_sha256' => null])]]);
        self::assertSame(200, $sent->getStatusCode(), (string) $sent->getBody());
        self::assertSame(['success', 'success'], $this->audited('agent.step'));
        $metadata = json_decode((string) $this->connection()->fetchOne(
            "SELECT metadata FROM security_audit_log WHERE event_type = 'agent.step' ORDER BY sequence_id LIMIT 1"
        ), true);
        self::assertEquals(['phase' => 'exploration', 'step' => 1, 'decision' => 'garde : permis', 'screenshot_sha256' => $sha], array_intersect_key($metadata, array_flip(['phase', 'step', 'decision', 'screenshot_sha256'])));

        $this->agent('PATCH', "/api/agent/runs/$run", $token, ['status' => 'failed']);
        self::assertSame(409, $this->agent('POST', $path, $token, ['events' => [$event()]])->getStatusCode(), 'nothing is added once it is over');
    }

    public function testTheJournalOfARequestReadsBackItsOwnRunsOnly(): void
    {
        $token = $this->paired()['token'];
        $id = $this->trainingRequest();
        $run = $this->json($this->agent('POST', '/api/agent/runs', $token, ['request_id' => $id]))['id'];
        $step = ['phase' => 'exploration', 'step' => 1, 'action' => 'key', 'decision' => 'fait', 'duration_ms' => 5];
        $this->agent('POST', "/api/agent/runs/$run/events", $token, ['events' => [$step, ['step' => 2] + $step]]);
        $other = $this->startRun($token);
        $this->agent('POST', "/api/agent/runs/$other/events", $token, ['events' => [['action' => 'regard'] + $step]]);

        $requests = "/api/workspaces/{$this->c->id()}/training-requests";
        $journal = $this->request('GET', "$requests/$id/journal", $this->c->creator);
        self::assertSame(200, $journal->getStatusCode(), (string) $journal->getBody());
        $runs = $this->json($journal)['data'];
        self::assertSame([$run], array_column($runs, 'id'));
        self::assertSame([1, 2], array_column($runs[0]['events'], 'step'), 'in order, and not the events of the other request');
        self::assertSame(403, $this->request('GET', "$requests/$id/journal", $this->c->learner)->getStatusCode());
    }
}
