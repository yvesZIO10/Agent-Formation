<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\{AccessDecisionService, AccessResourceDescriptorFactory};
use AgentWork\Application\{ConnectionGrants, MissionAccess, MissionMembership, MissionToolRegistryInterface, OperationGateway, MissionRunner, MissionArtifacts, MissionBillingInterface};
use AgentWork\Infrastructure\OpenAi\{AgentsClient, SessionConfiguration};
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
final class ClaudeSessionConfigurationTest extends TestCase
{
    private MissionStore $store;
    private array $requests = [];
    private array $mission;
    private \AgentWork\Infrastructure\Anthropic\SessionConfiguration $config;
    private mixed $oldSecret;
    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $this->store = new MissionStore($db); [$owner, $workspace] = Fixtures::userAndWorkspace();
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class) => match ($class) { UserEntity::class => $owner, WorkspaceEntity::class => $workspace, default => null });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($this->store, $em, $membership));

        $this->oldSecret = $_ENV['AGENT_WORK_MCP_SECRET'] ?? null; $_ENV['AGENT_WORK_MCP_SECRET'] = str_repeat('t', 40);
        $runtime = new RuntimeProfile(['mcp_url' => 'https://app.example/agent-work/mcp']);
        $http = new MockHttpClient(function ($method, $url, $options) {
            $body = is_string($options['body'] ?? null) && str_starts_with($options['body'], '{') ? json_decode($options['body'], true) : [];
            $path = parse_url($url, PHP_URL_PATH); $this->requests[] = [$method, $path, $body];
            if (str_starts_with($path, '/v1/models/')) return new MockResponse('{"id":"claude-pinned"}');
            if ($path === '/v1/agents') return new MockResponse(json_encode(['id' => 'agent_' . count($this->requests), 'version' => 2]));
            if ($path === '/v1/vaults') return new MockResponse('{"id":"vault_1"}');
            if ($path === '/v1/vaults/vault_1/credentials') return new MockResponse('{"id":"credential_1"}');
            if ($path === '/v1/files') return new MockResponse('{"id":"file_1"}');
            if ($path === '/v1/environments') return new MockResponse('{"id":"env_new"}');
            throw new \RuntimeException('Unexpected path ' . $path);
        });
        $openai = new AgentsClient($http, 'test'); $client = new \AgentWork\Infrastructure\Anthropic\ManagedAgentsClient($http, 'test');
        $registry = new \AgentWork\Application\Provider\ProviderRegistry(new \AgentWork\Infrastructure\OpenAi\SessionProvider($openai), new \AgentWork\Infrastructure\Anthropic\SessionProvider($client));
        $inputs = new \AgentWork\Application\MissionInputs($access, $this->createMock(\File\Infrastructure\FileService::class), $this->store, $openai, providers: $registry);
        $tools = $this->createMock(MissionToolRegistryInterface::class); $tools->method('definitions')->willReturn([['name' => 'write_report']]);
        $this->config = new \AgentWork\Infrastructure\Anthropic\SessionConfiguration($runtime, new \AgentWork\Infrastructure\Anthropic\Resources($this->store, $client), $client, new \AgentWork\Application\MissionGatewayToken(), $inputs, $tools);
        $profile = ['provider' => 'anthropic_managed_agents', 'environment' => ['type' => 'anthropic_hosted', 'environment_id' => 'env_1', 'files' => [['type' => 'inline', 'path' => 'brief.txt', 'data' => base64_encode('Brief')]]],
            'credits' => array_fill_keys(['input','cached_input','output','cache_write_5m','cache_write_1h','runtime_second','web_search','credits_per_usd'], 1),
            'tools' => ['write_report' => []], 'native_tools' => [['type' => 'agent_toolset_20260401', 'default_config' => ['enabled' => true]]],
            'anthropic' => ['skills' => [['type' => 'anthropic', 'skill_id' => 'docx', 'version' => '123']], 'agents' => [['type' => 'specialist', 'model' => 'claude-alias', 'instructions' => 'Specialist', 'tools' => ['write_report']], ['type' => 'advisor', 'model' => 'claude-alias']], 'outcome' => ['rubric' => 'Accurate', 'max_iterations' => 3]]];
        $this->mission = $this->store->create('mission', (string) $workspace->getId(), (string) $owner->getId(), 'test', ['sources' => [], 'collaborators' => [], 'context_revoked' => false, 'credit_cap' => 10,
            'attempt_id' => 'attempt_1', 'configuration' => ['model' => 'claude-alias', 'instructions' => 'Coordinator', 'sources' => [], 'profile' => $profile]], status: 'queued');
    }
    protected function tearDown(): void { if ($this->oldSecret === null) unset($_ENV['AGENT_WORK_MCP_SECRET']); else $_ENV['AGENT_WORK_MCP_SECRET'] = $this->oldSecret; }
    public function testTeamHasAttemptScopedMcpAndPinnedModelSkillsFilesAndOutcome(): void
    {
        $session = $this->config->build($this->mission, 'Produce report');
        $agents = array_values(array_filter($this->requests, fn ($r) => $r[1] === '/v1/agents'));
        self::assertCount(2, $agents);
        foreach ($agents as $agent) {
            self::assertSame('claude-pinned', $agent[2]['model']['id']);
            self::assertSame('https://app.example/agent-work/mcp/' . $this->mission['id'], $agent[2]['mcp_servers'][0]['url']);
            self::assertSame('always_ask', $agent[2]['tools'][0]['default_config']['permission_policy']['type']);
        }
        self::assertSame('Spécialiste : Specialist', $agents[0][2]['description'], 'the coordinator chooses a specialist by its name and job');
        self::assertSame('advisor', $agents[1][2]['multiagent']['agents'][1]['type']);
        self::assertSame('123', $agents[1][2]['skills'][0]['version']);
        self::assertSame('user.define_outcome', $session['initial_events'][0]['type']);
        self::assertSame('/brief.txt', $session['resources'][0]['mount_path']);
        self::assertSame(['vault_1'], $session['vault_ids']);
        $count = count($this->requests); self::assertSame($session, $this->config->build($this->mission, 'Produce report')); self::assertCount($count, $this->requests);
    }
    public function testManualModeAsksForThePersonsThingsNotForTheSandbox(): void
    {
        $this->config->build($this->mission, 'Produce report');
        $agent = array_values(array_filter($this->requests, fn ($r) => $r[1] === '/v1/agents'))[0][2];
        $policies = array_column(array_map(fn ($c) => ['name' => $c['name'], 'type' => $c['permission_policy']['type'] ?? null], $agent['tools'][0]['configs']), 'type', 'name');
        self::assertSame('always_ask', $agent['tools'][0]['default_config']['permission_policy']['type']);
        foreach (['write', 'edit', 'read', 'web_search'] as $name) { self::assertSame('always_allow', $policies[$name], $name); }
        self::assertSame('auto', $policies['bash'], 'on the open web, Anthropic judges each command');
    }
    public function testWebSearchNeedsTheOpenWebUnlessTheAgentListsItsSites(): void
    {
        // 07/10 : un réseau « limited » sans hôte coupe aussi web_search et web_fetch.
        $environment = function (array $profile): array {
            unset($profile['environment']['environment_id']);
            $payload = ['attempt_id' => bin2hex(random_bytes(4))] + $this->mission['payload']; $payload['configuration']['profile'] = $profile;
            $mission = $this->store->create('mission', $this->mission['workspace_id'], $this->mission['owner_id'], bin2hex(random_bytes(4)), $payload, status: 'queued');
            $this->requests = []; $this->config->build($mission, 'Search');
            return array_values(array_filter($this->requests, fn ($r) => $r[1] === '/v1/environments'))[0][2]['config']['networking']; };
        $profile = $this->mission['payload']['configuration']['profile'];
        self::assertSame(['type' => 'unrestricted'], $environment($profile));

        $closed = $profile; $closed['environment']['config']['networking'] = ['type' => 'limited', 'allowed_hosts' => ['insee.fr'], 'allow_mcp_servers' => true];
        self::assertSame(['insee.fr'], $environment($closed)['allowed_hosts']);
        $agent = array_values(array_filter($this->requests, fn ($r) => $r[1] === '/v1/agents'))[0][2];
        self::assertSame('always_allow', array_column($agent['tools'][0]['configs'], null, 'name')['bash']['permission_policy']['type']);

        $offline = $profile; $offline['native_tools'] = [['type' => 'agent_toolset_20260401', 'default_config' => ['enabled' => true], 'configs' => [['name' => 'web_search', 'enabled' => false], ['name' => 'web_fetch', 'enabled' => false]]]];
        self::assertSame(['type' => 'limited', 'allowed_hosts' => [], 'allow_mcp_servers' => true], $environment($offline));
    }
    public function testAnAgentWithoutClaudeToolsStillReadsTheFilesItIsGiven(): void
    {
        // 23/09 : Anthropic refuse de monter des fichiers sans l'outil de lecture.
        $this->mission['payload']['configuration']['profile']['native_tools'] = [];
        unset($this->mission['payload']['configuration']['profile']['anthropic']['agents']);
        $this->config->build($this->mission, 'Read');
        $agent = array_values(array_filter($this->requests, fn ($r) => $r[1] === '/v1/agents'))[0][2];
        $toolset = array_values(array_filter($agent['tools'], fn ($t) => ($t['type'] ?? '') === 'agent_toolset_20260401'))[0];
        self::assertFalse($toolset['default_config']['enabled']);
        $configs = array_column($toolset['configs'], null, 'name');
        self::assertTrue($configs['read']['enabled']);
        self::assertArrayNotHasKey('enabled', $configs['grep'], 'rien d’autre n’est activé');
    }
    public function testPlanModeDisablesNativeFilesystemWrites(): void
    {
        $this->mission['payload']['authorization_mode'] = 'plan';
        $this->config->build($this->mission, 'Read');
        foreach ($this->requests as $request) {
            if ($request[1] !== '/v1/agents') continue;
            $configs = array_column($request[2]['tools'][0]['configs'], null, 'name');
            self::assertFalse($configs['bash']['enabled']); self::assertFalse($configs['write']['enabled']); self::assertFalse($configs['edit']['enabled']);
        }
    }
}
