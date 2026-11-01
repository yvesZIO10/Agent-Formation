<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Application\{MissionVaultOperations, MissionToolRegistryInterface};
use AgentWork\Infrastructure\OpenAi\{AgentsClient, SessionConfiguration};
use AgentWork\Infrastructure\Persistence\{MissionStore, AgentWorkSchema};
use AgentWork\Infrastructure\RuntimeProfile;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\{MockHttpClient, Response\MockResponse};
use Tests\Support\Fixtures;
use User\Domain\ValueObjects\Role;
final class VaultOperationsTest extends TestCase
{
    public function testOperatorCanResolveOnePersistedCreationCandidateWithoutSeeingSecrets(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db); [$admin] = Fixtures::userAndWorkspace(); $admin->setRole(Role::ADMIN);
        $mission = $store->create('mission', 'ws', 'owner', 'mission-reconcile', ['attempt_id' => 'attempt'], status: 'running');
        $run = $store->create('run', 'ws', 'owner', 'run-reconcile', [], $mission['id'], 'done');
        $vault = $store->create('vault', 'ws', 'owner', 'vault-reconcile', ['attempt_id' => 'attempt',
            'creation_started' => true, 'reconciliation_reason' => 'ambiguous_candidates',
            'creation_candidates' => [['id' => 'vault_candidate', 'name' => 'Avatawork mission gateway']]], $mission['id'], 'reconciliation');
        $configuration = new SessionConfiguration(new RuntimeProfile([]), $this->createMock(MissionToolRegistryInterface::class));
        $service = new MissionVaultOperations($store, new AgentsClient(new MockHttpClient(), 'fake'), $configuration);
        $input = ['vault_id' => $vault['id'], 'operation' => 'reconcile_creation', 'candidate_id' => 'vault_candidate',
            'evidence' => 'Identifiant vérifié dans le journal fournisseur', 'reviewed' => true];
        $result = $service->request($admin, $input, 'reconcile');
        self::assertSame('accepted', $result['status']);
        $vault = $store->get($vault['id']);
        self::assertSame('vault_candidate', $vault['payload']['provider_id']);
        self::assertArrayNotHasKey('creation_candidates', $vault['payload']);
        self::assertSame('active', $store->get($run['id'])['status']);
        self::assertStringNotContainsString('token', MissionStore::json($vault['payload']));
        self::assertSame($result, $service->request($admin, $input, 'reconcile'));
    }

    public function testLostRotationResponseKeepsGatewayBlockedAndReusesSameToken(): void
    {
        $previous = $_ENV['AGENT_WORK_MCP_SECRET'] ?? null; $_ENV['AGENT_WORK_MCP_SECRET'] = str_repeat('test-only-', 5);
        try {
            $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $schema = new Schema(); AgentWorkSchema::addTo($schema);
            foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
            $store = new MissionStore($db); [$admin] = Fixtures::userAndWorkspace(); $admin->setRole(Role::ADMIN);
            $mission = $store->create('mission', 'ws', 'owner', 'mission', ['attempt_id' => 'attempt', 'attempt_number' => 1], status: 'running');
            $vault = $store->create('vault', 'ws', 'owner', 'vault', ['attempt_id' => 'attempt', 'provider_id' => 'v_1', 'credential_id' => 'c_1'], $mission['id'], 'active');
            $configuration = new SessionConfiguration(new RuntimeProfile([]), $this->createMock(MissionToolRegistryInterface::class));
            $original = $configuration->token($mission); $tokens = []; $deletes = 0;
            $http = new MockHttpClient(function ($method, $url, $options) use (&$tokens, &$deletes, $store, $mission, $original) {
                self::assertTrue($store->get($mission['id'])['payload']['gateway_suspended']);
                if ($method === 'DELETE') { ++$deletes; return new MockResponse('', ['http_code' => 404]); }
                self::assertSame('POST', $method); self::assertStringEndsWith('/vaults/v_1/credentials/c_1', $url);
                $tokens[] = json_decode($options['body'], true)['auth']['token']; self::assertNotSame($original, end($tokens));
                return new MockResponse(count($tokens) === 1 ? '' : '{"id":"c_1"}', ['http_code' => count($tokens) === 1 ? 502 : 200]);
            });
            $service = new MissionVaultOperations($store, new AgentsClient($http, 'fake'), $configuration);
            $input = ['vault_id' => $vault['id'], 'operation' => 'rotate', 'reviewed' => true];
            $job = $service->request($admin, $input, 'rotation');
            self::assertSame($job, $service->request($admin, $input, 'rotation'));
            self::assertNotSame($original, $configuration->token($store->get($mission['id'])));
            $service->dispatch(); self::assertTrue($store->get($mission['id'])['payload']['gateway_suspended']);
            $retry = $store->get($job['id']); $retry['next_at'] = 0; $store->save($retry);
            $service->dispatch(); self::assertSame($tokens[0], $tokens[1]);
            self::assertFalse($store->get($mission['id'])['payload']['gateway_suspended']);
            self::assertSame('done', $store->get($job['id'])['status']);
            $remove = $service->request($admin, ['vault_id' => $vault['id'], 'operation' => 'delete', 'reviewed' => true], 'delete');
            self::assertTrue($store->get($mission['id'])['payload']['cancel_requested']);
            $service->dispatch(); $service->dispatch();
            self::assertSame(1, $deletes); self::assertSame('done', $store->get($remove['id'])['status']);
            self::assertSame('deleted', $store->get($vault['id'])['status']);
            self::assertStringNotContainsString($tokens[0], MissionStore::json(iterator_to_array($store->all('vault', 'ws'), false)));
        } finally { if ($previous === null) unset($_ENV['AGENT_WORK_MCP_SECRET']); else $_ENV['AGENT_WORK_MCP_SECRET'] = $previous; }
    }

    public function testRotationForReplacedAttemptIsSupersededWithoutProviderCall(): void
    {
        $previous = $_ENV['AGENT_WORK_MCP_SECRET'] ?? null; $_ENV['AGENT_WORK_MCP_SECRET'] = str_repeat('test-only-', 5);
        try {
            $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $schema = new Schema(); AgentWorkSchema::addTo($schema);
            foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
            $store = new MissionStore($db); [$admin] = Fixtures::userAndWorkspace(); $admin->setRole(Role::ADMIN);
            $mission = $store->create('mission', 'ws', 'owner', 'mission-replaced', ['attempt_id' => 'attempt-1'], status: 'running');
            $vault = $store->create('vault', 'ws', 'owner', 'vault-replaced', ['attempt_id' => 'attempt-1', 'provider_id' => 'v_1', 'credential_id' => 'c_1'], $mission['id'], 'active');
            $configuration = new SessionConfiguration(new RuntimeProfile([]), $this->createMock(MissionToolRegistryInterface::class));
            $http = new MockHttpClient(function () { self::fail('A superseded rotation must not call the provider'); });
            $service = new MissionVaultOperations($store, new AgentsClient($http, 'fake'), $configuration);
            $job = $service->request($admin, ['vault_id' => $vault['id'], 'operation' => 'rotate', 'reviewed' => true], 'rotation-replaced');
            $mission = $store->get($mission['id']); $mission['payload']['attempt_id'] = 'attempt-2'; $store->save($mission);
            $service->dispatch();
            self::assertSame('superseded', $store->get($job['id'])['status']);
            self::assertTrue($store->get($mission['id'])['payload']['gateway_suspended']);
        } finally { if ($previous === null) unset($_ENV['AGENT_WORK_MCP_SECRET']); else $_ENV['AGENT_WORK_MCP_SECRET'] = $previous; }
    }
}
