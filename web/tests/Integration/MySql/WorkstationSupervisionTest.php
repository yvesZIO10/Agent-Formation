<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\WorkstationSupervision;
use User\Domain\ValueObjects\Role;

/**
 * Lot 9, PR 1 : real-time workstation supervision, telemetry heartbeat,
 * outdated agent version detection, workspace & super-admin fleet endpoints,
 * and automated offline-with-queue / repeated-failure alerts.
 */
final class WorkstationSupervisionTest extends AgentTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    protected function tearDown(): void
    {
        unset($_ENV['AGENT_TARGET_VERSION']);
        parent::tearDown();
    }

    public function testHeartbeatRecordsTelemetryDetectsOutdatedAgentAndUpdatesSupervisionSummary(): void
    {
        $_ENV['AGENT_TARGET_VERSION'] = '1.5.0';
        $ws = $this->paired(name: 'Poste Studio 1');

        // 1. Agent sends heartbeat with older version 1.4.2 and busy state.
        $hb = $this->agent('POST', '/api/agent/heartbeat', $ws['token'], [
            'agent_version' => '1.4.2',
            'os_version' => 'Windows 11 24H2',
            'state' => 'recording',
            'disk_free_mb' => 42000,
            'metrics' => ['cpu_pct' => 28, 'ram_free_mb' => 6144],
        ]);
        self::assertSame(200, $hb->getStatusCode(), (string) $hb->getBody());
        $hbData = $this->json($hb);
        self::assertTrue($hbData['ok']);
        self::assertSame('busy', $hbData['live_status']);
        self::assertSame('1.5.0', $hbData['target_agent_version']);
        self::assertTrue($hbData['update_required']);

        // Queue a request so queue depth is reflected.
        $this->trainingRequest();

        // Workspace supervision endpoint returns enriched summary + item telemetry.
        $listResp = $this->request('GET', "$this->base/workstations", $this->c->admin);
        self::assertSame(200, $listResp->getStatusCode(), (string) $listResp->getBody());
        $list = $this->json($listResp);
        self::assertSame(1, $list['summary']['busy']);
        self::assertSame(1, $list['summary']['outdated']);
        self::assertSame(1, $list['summary']['queued_requests']);
        self::assertSame('1.4.2', $list['data'][0]['agent_version']);
        self::assertSame('Windows 11 24H2', $list['data'][0]['os_version']);
        self::assertSame(42000, $list['data'][0]['disk_free_mb']);
        self::assertTrue($list['data'][0]['outdated']);
        self::assertSame(1, $list['data'][0]['queued_requests']);

        // 2. Agent upgrades to 1.5.0 and goes idle -> live_status becomes online & update_required = false.
        $hb2 = $this->json($this->agent('POST', '/api/agent/heartbeat', $ws['token'], [
            'agent_version' => '1.5.0',
            'state' => 'idle',
            'last_error' => null,
        ]));
        self::assertSame('online', $hb2['live_status']);
        self::assertFalse($hb2['update_required']);

        // 3. Passive X-Agent-Version header on /requests/next also updates version.
        $poll = $this->request('GET', '/api/agent/requests/next', null, [], [
            'Authorization' => "Bearer {$ws['token']}",
            'X-Agent-Version' => '1.5.1',
            'X-Agent-Os' => 'Windows 11 Pro',
        ]);
        self::assertSame(200, $poll->getStatusCode());
        $afterPoll = $this->json($this->request('GET', "$this->base/workstations", $this->c->admin))['data'][0];
        self::assertSame('1.5.1', $afterPoll['agent_version']);
        self::assertSame('Windows 11 Pro', $afterPoll['os_version']);
    }

    public function testSuperAdminFleetEndpointEnforcesAdminAccessAndAggregatesAcrossCompanies(): void
    {
        $wsA = $this->paired(name: 'PC Alpha');
        $other = $this->company('fleet-beta');
        $wsB = $this->paired($other, name: 'PC Beta');

        $this->agent('POST', '/api/agent/heartbeat', $wsA['token'], ['agent_version' => '1.5.0', 'state' => 'idle']);
        $this->agent('POST', '/api/agent/heartbeat', $wsB['token'], ['agent_version' => '1.5.0', 'state' => 'error', 'last_error' => 'Caméra verrouillée']);

        // Ordinary users cannot reach /admin/api/workstations (AuthorizationMiddleware refuses with 401).
        self::assertSame(401, $this->request('GET', '/admin/api/workstations', $this->c->owner)->getStatusCode());
        self::assertSame(401, $this->request('GET', '/admin/api/workstations', $this->c->learner)->getStatusCode());

        $superAdmin = $this->user('super-fleet@test.local');
        $superAdmin->setRole(Role::ADMIN);
        $this->em()->flush();
        $fleetResp = $this->request('GET', '/admin/api/workstations', $superAdmin);
        self::assertSame(200, $fleetResp->getStatusCode(), (string) $fleetResp->getBody());
        $fleet = $this->json($fleetResp);
        self::assertSame(2, $fleet['summary']['total']);
        self::assertSame(1, $fleet['summary']['online']);
        self::assertSame(1, $fleet['summary']['error']);

        // Filter by live status = error returns only PC Beta.
        $onlyErr = $this->json($this->request('GET', '/admin/api/workstations?status=error', $superAdmin));
        self::assertCount(1, $onlyErr['data']);
        self::assertSame('PC Beta', $onlyErr['data'][0]['name']);
        self::assertSame('Caméra verrouillée', $onlyErr['data'][0]['last_error']);

        // StatusApi includes workstations fleet counts.
        $status = $this->json($this->request('GET', '/admin/api/status', $superAdmin));
        self::assertSame(2, $status['workstations']['total']);
    }

    public function testCheckAlertsFlagsOfflineWithQueueAndRepeatedFailures(): void
    {
        $ws = $this->paired(name: 'PC Compta Fragile');
        // Create 3 consecutive failed runs.
        for ($i = 0; $i < 3; $i++) {
            $reqId = $this->trainingRequest();
            $runId = $this->json($this->agent('POST', '/api/agent/runs', $ws['token'], ['request_id' => $reqId]))['id'];
            self::assertSame(200, $this->agent('PATCH', "/api/agent/runs/$runId", $ws['token'], ['status' => 'failed', 'reason' => 'Timeout écran'])->getStatusCode());
        }
        // Leave 1 request waiting in queue & backdate workstation last_seen_at to 30 minutes ago.
        $this->trainingRequest();
        $this->connection()->executeStatement(
            "UPDATE workstation SET last_seen_at = NOW() - INTERVAL 30 MINUTE WHERE id = UNHEX(?)",
            [str_replace('-', '', $ws['id'])],
        );

        $raised = $this->service(WorkstationSupervision::class)->checkAlerts();
        self::assertSame(2, $raised, '1 offline-with-queue alert + 1 repeated-failure alert');

        // Company owner receives bell notifications (deduplicated on second check).
        $notifs = $this->json($this->request('GET', "$this->base/notifications", $this->c->owner))['data'];
        $workstationNotifs = array_values(array_filter($notifs, static fn(array $n): bool => $n['kind'] === 'workstation_alert'));
        self::assertCount(2, $workstationNotifs);

        // Running checkAlerts again immediately does not duplicate bell notifications.
        $this->service(WorkstationSupervision::class)->checkAlerts();
        $notifsAfter = $this->json($this->request('GET', "$this->base/notifications", $this->c->owner))['data'];
        $workstationNotifsAfter = array_values(array_filter($notifsAfter, static fn(array $n): bool => $n['kind'] === 'workstation_alert'));
        self::assertCount(2, $workstationNotifsAfter);
    }
}
