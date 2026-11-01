<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Application\MissionObservability;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\{MockHttpClient, Response\MockResponse};
use Watch\Infrastructure\Observability\OtlpHttpWatchTelemetry;
final class MissionObservabilityTest extends TestCase
{
    public function testHeartbeatAndAggregateMetricsDoNotContainMissionContent(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $mission = $store->create('mission', 'private-company', 'private-person', 'm', ['prompt' => 'Highly confidential prompt', 'created_by_trigger' => 'chat'], status: 'running');
        $db->executeStatement('UPDATE agent_work_record SET created_at = ? WHERE id = ?', [time() - 5, $mission['id']]);
        $store->appendEvent($mission['id'], 'mission.session_created', []);
        $store->create('item', 'private-company', 'private-person', 'first-step', ['item' => ['type' => 'message']], $mission['id'], 'done');
        $silent = $store->create('mission', 'private-company', 'private-person', 'silent', ['prompt' => 'Secret second prompt', 'created_by_trigger' => 'chat'], status: 'running');
        $db->executeStatement('UPDATE agent_work_record SET created_at = ? WHERE id = ?', [time() - 35, $silent['id']]);
        $store->create('command', 'private-company', 'private-person', 'rejected-message', ['type' => 'message'], $mission['id'], 'rejected');
        // Départ 3 s après la création ; la même consigne deux fois dans une conversation ; un travail garé depuis deux heures.
        $attempt = $store->create('attempt', 'private-company', 'private-person', 'attempt-1', [], $mission['id'], 'running');
        $db->executeStatement('UPDATE agent_work_record SET created_at = ? WHERE id = ?', [time() - 2, $attempt['id']]);
        foreach (['twice-1', 'twice-2'] as $key) { $store->create('mission', 'private-company', 'private-person', $key, ['prompt' => 'Same', 'conversation_id' => 'c-1', 'created_by_trigger' => 'chat'], status: 'succeeded'); }
        $parked = $store->create('mission', 'private-company', 'private-person', 'parked', ['waiting_since' => time() - 7200], status: 'waiting_budget');
        $store->create('run', 'private-company', 'private-person', 'parked-run', [], $parked['id'], 'active');
        // Deux livrables de ce travail, dont un ouvert.
        $store->create('artifact', 'private-company', 'private-person', 'delivered-1', ['path' => 'secret-name.md', 'opened_at' => time(), 'edited_at' => time()], $mission['id'], 'done');
        $store->create('artifact', 'private-company', 'private-person', 'delivered-2', ['path' => 'other-secret.md'], $mission['id'], 'done');
        $store->create('operation', 'private-company', 'private-person', 'a', [], status: 'pending');
        $store->create('operation', 'private-company', 'private-person', 'b', [], status: 'done');
        $sent = [];
        $client = new MockHttpClient(function ($method, $url, $options) use (&$sent) { $sent = json_decode($options['body'], true); return new MockResponse(''); });
        $previous = $_ENV['AGENT_WORK_OTEL_ENDPOINT'] ?? null;
        $_ENV['AGENT_WORK_OTEL_ENDPOINT'] = 'https://otel.example.test';
        try {
            $telemetry = new OtlpHttpWatchTelemetry($client, new NullLogger());
            $service = new MissionObservability($db, $store, new RuntimeProfile(['enabled' => true, 'dispatcher_max_staleness_seconds' => 60]), $telemetry);
            self::assertFalse($service->isFresh());
            $values = $service->sample(); self::assertTrue($service->isFresh());
            self::assertSame(2, array_column($values, 'value', 'name')['sessions_without_run']);
            self::assertGreaterThanOrEqual(5, array_column($values, 'value', 'name')['chat_first_agent_item_seconds_24h']);
            self::assertGreaterThanOrEqual(5, array_column($values, 'value', 'name')['chat_first_provider_ready_seconds_24h']);
            self::assertSame(1, array_column($values, 'value', 'name')['chat_no_first_item_after_15s_24h']);
            self::assertSame(1, array_column($values, 'value', 'name')['chat_active_without_progress_30s_24h']);
            self::assertSame(1, array_column($values, 'value', 'name')['chat_message_commands_rejected_24h']);
            self::assertEquals(3, array_column($values, 'value', 'name')['chat_start_seconds_24h']);
            self::assertSame(1, array_column($values, 'value', 'name')['chat_possible_duplicate_missions_24h']);
            self::assertSame(1, array_column($values, 'value', 'name')['missions_parked_over_1h']);
            self::assertSame(2, array_column($values, 'value', 'name')['chat_deliverables_24h']);
            self::assertEquals(50, array_column($values, 'value', 'name')['chat_deliverables_opened_percent_24h']);
            self::assertEquals(50, array_column($values, 'value', 'name')['chat_deliverables_edited_percent_24h']);
            $metrics = $sent['resourceMetrics'][0]['scopeMetrics'][0]['metrics'];
            $records = array_values(array_filter($metrics, fn ($m) => $m['name'] === 'agent_work.records'));
            self::assertCount(1, $records); self::assertCount(5, $records[0]['gauge']['dataPoints']); // operations a et b, l'essai, le run garé et les livrables
            $encoded = json_encode($sent); self::assertStringNotContainsString('private-', $encoded); self::assertStringNotContainsString('confidential', $encoded);
            $heartbeat = $store->byKey('health', 'platform', 'mission-dispatcher'); $heartbeat['payload']['sampled_at'] = time() - 120; $store->save($heartbeat);
            self::assertFalse($service->isFresh());
        } finally { if ($previous === null) { unset($_ENV['AGENT_WORK_OTEL_ENDPOINT']); } else { $_ENV['AGENT_WORK_OTEL_ENDPOINT'] = $previous; } }
    }

    public function testConfiguredThresholdCreatesAndResolvesOperatorIncident(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $store->create('mission', 'workspace', 'owner', 'unfollowed', [], status: 'running');
        $telemetry = new OtlpHttpWatchTelemetry(new MockHttpClient(), new NullLogger());
        $profile = new RuntimeProfile(['enabled' => true, 'dispatcher_max_staleness_seconds' => 60,
            'alert_thresholds' => ['sessions_without_run' => 0]]);
        $service = new MissionObservability($db, $store, $profile, $telemetry);
        $service->sample();
        $incident = $store->byKey('incident', 'platform', 'metric:sessions_without_run');
        self::assertSame('alert', $incident['status']);
        self::assertSame('/admin/settings/missions', $incident['payload']['operator_path']);
        self::assertSame(1, $incident['payload']['value']);

        $mission = $store->list('mission', 'workspace')[0];
        $store->create('run', 'workspace', 'owner', 'active-run', [], $mission['id'], 'active');
        $service->sample();
        self::assertSame('resolved', $store->get($incident['id'])['status']);
        self::assertSame(0, $store->get($incident['id'])['payload']['value']);
    }
}
