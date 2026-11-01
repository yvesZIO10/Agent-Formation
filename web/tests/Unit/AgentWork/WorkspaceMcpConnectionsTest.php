<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\{ClaudeMissionRunner, McpForAgents, MissionService};
use AgentWork\Domain\{AgentMcpException, AuthorizationMode, MissionException, Provider};
use AgentWork\Infrastructure\Anthropic\{Connections, ManagedAgentsClient, Resources};
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use ArrayIterator;
use Billing\Domain\Entities\{PlanEntity, SubscriptionEntity};
use Billing\Domain\ValueObjects\{BillingCycle, PlanConfig, Price, Title};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Mcp\Application\Services\ConnectorPolicy;
use Mcp\Domain\Entities\{ConnectionEntity, ConnectorEntity};
use Mcp\Domain\Exceptions\ConnectionNotFoundException;
use Mcp\Domain\Repositories\{ConnectionRepositoryInterface, ConnectorRepositoryInterface};
use Mcp\Domain\Services\{ToolGrouper, ToolKeyFactory};
use Mcp\Domain\ValueObjects\{AuthMode, HeaderSpecs, Name, Permission, ServerUrl, Status};
use Mcp\Infrastructure\Credentials\{Credential, CredentialStore};
use Mcp\Infrastructure\OAuth\{ClientRegistrar, TokenClient};
use Mcp\Infrastructure\Secrets;
use Mcp\Infrastructure\Sync\{HeaderParamReader, SchemaSanitiser, ToolSynchroniser};
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Crypto\{KeyProvider, OpenSslEncrypter};
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\{ConnectorsFixture, Fixtures};
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The person's 5.1 connectors reach Claude and OpenAI at launch (k05):
 * resolved from their own connections, checked again at every tick, and each
 * tool's permission crossed with the mission's authorization mode.
 */
final class WorkspaceMcpConnectionsTest extends TestCase
{
    private const AGENT = '019f50c7-4ab7-713a-8f0f-0000000000ae';
    private const URL = 'https://mcp.example.com/api/mcp';

    private MissionStore $store;
    private McpForAgents $agents;
    private UserEntity $owner;
    private UserEntity $other;
    private WorkspaceEntity $workspace;
    private array $requests = [];

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
        }
        $this->store = new MissionStore($db);

        [$this->owner, $this->workspace] = Fixtures::userAndWorkspace();
        [$this->other] = Fixtures::userAndWorkspace();
        ConnectorsFixture::allowConnectors($this->workspace);
        $this->fixture = new ConnectorsFixture($this->createMock(ConnectorRepositoryInterface::class));
        $this->agents = $this->fixture->agents;
    }

    private ConnectorsFixture $fixture;

    private function connection(string $name = "L'Agence X", ?UserEntity $user = null, array $headers = ['Authorization' => 'Bearer good-token-123456'], AuthMode $auth = AuthMode::NONE): ConnectionEntity
    {
        return $this->fixture->connection($this->workspace, $user ?? $this->owner, $name, $headers, $auth, self::URL);
    }

    private function id(ConnectionEntity $c): string
    {
        return (string) $c->getId()->getValue();
    }

    private function permission(ConnectionEntity $c, string $tool, Permission $p): void
    {
        $this->fixture->permission($c, $tool, $p);
    }

    private function mission(array $chosen, string $mode = AuthorizationMode::MANUAL, array $collaborators = [], ?string $workspace = null, bool $unattended = false): array
    {
        return $this->store->create('mission', $workspace ?? (string) $this->workspace->getId()->getValue(), (string) $this->owner->getId()->getValue(),
            'mission-' . count($this->requests) . microtime(), ['collaborators' => $collaborators, 'attempt_id' => 'attempt_1', 'authorization_mode' => $mode,
                'configuration' => ['agent_definition_id' => self::AGENT, 'mcp_connections' => $chosen, 'profile' => ['provider' => Provider::ANTHROPIC], 'unattended' => $unattended]], status: 'queued');
    }

    private function claude(): Connections
    {
        $http = new MockHttpClient(function ($method, $url, $options) {
            $path = parse_url($url, PHP_URL_PATH);
            $this->requests[] = [$method, $path, json_decode($options['body'] ?? '[]', true)];
            return match (true) {
                $method === 'DELETE' => new MockResponse('{}'),
                $path === '/v1/vaults' => new MockResponse('{"id":"vault_' . count($this->requests) . '"}'),
                str_ends_with($path, '/credentials') => new MockResponse('{"id":"credential_' . count($this->requests) . '"}'),
                default => throw new \RuntimeException('Unexpected ' . $path),
            };
        });
        return new Connections(new Resources($this->store, new ManagedAgentsClient($http, 'test')), $this->agents);
    }

    public function testALaunchTakesThePersonsUsableConnections(): void
    {
        $mine = $this->connection();
        $this->connection('Pas à moi', $this->other);
        $off = $this->connection('Coupée');
        $off->setStatus(Status::INACTIVE);

        $chosen = $this->agents->forMission((string) $this->workspace->getId()->getValue(), (string) $this->owner->getId()->getValue(), self::AGENT, Provider::ANTHROPIC);

        self::assertSame([['id' => $this->id($mine), 'name' => "L'Agence X"]], $chosen);
        self::assertSame(["L'Agence X"], $this->agents->namesForAgent((string) $this->workspace->getId()->getValue(), (string) $this->owner->getId()->getValue(), self::AGENT));
    }

    public function testAConnectorOpenedToSomeAgentsOnlyServesThem(): void
    {
        $c = $this->connection();
        $ws = (string) $this->workspace->getId()->getValue();
        $me = (string) $this->owner->getId()->getValue();
        $mission = $this->mission([['id' => $this->id($c), 'name' => "L'Agence X"]]);

        $c->getConnector()->setAgentIds(['019f50c7-4ab7-713a-8f0f-0000000000ff']);

        self::assertSame([], $this->agents->forMission($ws, $me, self::AGENT, Provider::ANTHROPIC));
        self::assertSame([], $this->agents->namesForAgent($ws, $me, self::AGENT));
        $this->assertRevoked($mission, 'mcp_connection_revoked:' . $this->id($c));

        $c->getConnector()->setAgentIds([self::AGENT]);
        self::assertSame([['id' => $this->id($c), 'name' => "L'Agence X"]], $this->agents->forMission($ws, $me, self::AGENT, Provider::ANTHROPIC));
        $this->claude()->assertAccess($mission);
    }

    public function testAWorkspaceWideKeyReachesTheAgentWithoutTheMemberTypingIt(): void
    {
        // The member connected without entering anything: the manager set the key for everyone.
        $c = $this->connection(headers: []);
        $c->getConnector()->setHeaderSpecs(new HeaderSpecs([['name' => 'Authorization', 'required' => true]]));
        $this->fixture->share($c->getConnector(), ['Authorization' => 'Bearer workspace-key-123456']);

        $this->claude()->mcp($this->mission([['id' => $this->id($c), 'name' => "L'Agence X"]]));

        self::assertSame(['type' => 'static_bearer', 'mcp_server_url' => self::URL, 'token' => 'workspace-key-123456'], $this->requests[1][2]['auth']);
    }

    public function testClaudeReceivesThePersonsOAuthTokenAndWhatRenewingItTakes(): void
    {
        $c = $this->connection('CRM', headers: [], auth: AuthMode::OAUTH);
        $context = new \Mcp\Domain\ValueObjects\AuthorizationContext(
            new \Mcp\Domain\ValueObjects\Issuer('https://login.example.com/tenant/v2.0'),
            'https://login.example.com/tenant/v2.0/token',
            new \Mcp\Domain\ValueObjects\ClientId('https://avatawork.example/connectors/client-metadata.json'),
            \Mcp\Domain\ValueObjects\OAuthClientSource::METADATA_DOCUMENT,
            \Mcp\Domain\ValueObjects\ClientAuthMethod::NONE,
            new \Mcp\Domain\ValueObjects\RedirectUri('https://avatawork.example/connectors/callback'),
            self::URL,
        );
        $this->fixture->credentials->write($c, new \Mcp\Infrastructure\Credentials\Credential(
            [],
            $context,
            new \Mcp\Infrastructure\OAuth\TokenSet('oauth-access-1', 'oauth-refresh-1', time() + 3600, null)
        ));

        $this->claude()->mcp($this->mission([['id' => $this->id($c), 'name' => 'CRM']]));

        $auth = $this->requests[1][2]['auth'];
        self::assertSame(['type' => 'mcp_oauth', 'mcp_server_url' => self::URL, 'access_token' => 'oauth-access-1'],
            array_intersect_key($auth, ['type' => 1, 'mcp_server_url' => 1, 'access_token' => 1]));
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $auth['expires_at']);
        self::assertSame(['refresh_token' => 'oauth-refresh-1', 'client_id' => 'https://avatawork.example/connectors/client-metadata.json',
            'token_endpoint' => 'https://login.example.com/tenant/v2.0/token', 'token_endpoint_auth' => ['type' => 'none']], $auth['refresh']);
    }

    public function testMovingAConnectorToAnotherServerDropsTheWorkspaceKey(): void
    {
        $connector = $this->connection(headers: [])->getConnector();
        $connector->setHeaderSpecs(new HeaderSpecs([['name' => 'Authorization', 'required' => true]]));
        $this->fixture->share($connector, ['Authorization' => 'Bearer workspace-key-123456']);

        $connector->setServerUrl(new ServerUrl(self::URL));
        self::assertFalse($connector->getSharedCredential()->isEmpty(), 'same server, same key');

        $connector->setServerUrl(new ServerUrl('https://elsewhere.example.net/mcp'));
        self::assertTrue($connector->getSharedCredential()->isEmpty(), 'the owner\'s key never follows the connector to another server');
    }

    public function testAConnectionWaitingForASignInIsLeftOutAndNamed(): void
    {
        $id = $this->id($this->connection('CRM', headers: [], auth: AuthMode::OAUTH));
        $leftOut = [];

        self::assertSame([], $this->agents->forMission((string) $this->workspace->getId()->getValue(), (string) $this->owner->getId()->getValue(), self::AGENT, Provider::ANTHROPIC, $leftOut));
        self::assertSame([['id' => $id, 'name' => 'CRM', 'reason' => 'mcp_connection_auth_required']], $leftOut);
    }

    public function testAnAgentCannotCarryAnotherHeaderAndSaysSoInsteadOfDroppingIt(): void
    {
        $id = $this->id($this->connection(headers: ['X-Api-Key' => 'secret']));
        foreach ([Provider::ANTHROPIC, Provider::OPENAI] as $provider) {
            try {
                $this->agents->forMission((string) $this->workspace->getId()->getValue(), (string) $this->owner->getId()->getValue(), self::AGENT, $provider);
                self::fail();
            } catch (AgentMcpException $e) {
                self::assertSame('mcp_connection_provider_unsupported', $e->reason);
            }
        }
        unset($id);
    }

    public function testClaudeGetsAnAttemptVaultTheServerAndOnlyTheToolsItMayUse(): void
    {
        $c = $this->connection();
        $this->permission($c, 'chercher_capacites', Permission::NEVER);
        $mission = $this->mission([['id' => $this->id($c), 'name' => "L'Agence X"]]);

        $mcp = $this->claude()->mcp($mission);

        self::assertSame([['type' => 'url', 'name' => 'mcp_0', 'url' => self::URL]], $mcp['servers']);
        self::assertSame(['mcp_0' => "L'Agence X"], $mcp['labels']);
        self::assertSame(['type' => 'static_bearer', 'mcp_server_url' => self::URL, 'token' => 'good-token-123456'], $this->requests[1][2]['auth']);
        self::assertSame(['type' => 'mcp_toolset', 'mcp_server_name' => 'mcp_0', 'default_config' => ['enabled' => false], 'configs' => [
            ['name' => 'chercher_capacites', 'enabled' => false],
            ['name' => 'lire', 'enabled' => true, 'permission_policy' => ['type' => 'always_allow']],
            ['name' => 'ecrire', 'enabled' => true, 'permission_policy' => ['type' => 'always_ask']],
        ]], $mcp['tools'][0]);
        // Same attempt, same vault: a rebuilt session creates nothing new.
        $count = count($this->requests);
        $this->claude()->mcp($mission);
        self::assertCount($count, $this->requests);
    }

    public function testARoutineInFullAccessStopsForItsOwnerBeforeAnAskingTool(): void
    {
        $c = $this->connection();
        $chat = $this->claude()->mcp($this->mission([['id' => $this->id($c), 'name' => "L'Agence X"]], AuthorizationMode::BYPASS));
        $routine = $this->claude()->mcp($this->mission([['id' => $this->id($c), 'name' => "L'Agence X"]], AuthorizationMode::BYPASS, unattended: true));

        $policy = fn (array $mcp) => array_column(array_map(fn ($t) => ['n' => $t['name'], 'p' => $t['enabled'] ? $t['permission_policy']['type'] : 'off'], $mcp['tools'][0]['configs']), 'p', 'n');
        // Full access chosen by a person in the chat: « ask » runs in their name.
        self::assertSame('always_allow', $policy($chat)['ecrire']);
        // The same tool in a routine: Claude stops and the owner is asked.
        self::assertSame('always_ask', $policy($routine)['ecrire']);
        self::assertSame('always_allow', $policy($routine)['lire']);
    }

    public function testOpenAiInARoutineGetsNoToolThatWaitsForAnAnswer(): void
    {
        $c = $this->connection();
        $http = new MockHttpClient(fn ($method, $url) => new MockResponse(str_ends_with((string) parse_url($url, PHP_URL_PATH), '/vaults') ? '{"id":"vault_openai"}' : '{"id":"cred_1"}'));
        $tools = $this->createMock(\AgentWork\Application\MissionToolRegistryInterface::class);
        $tools->method('definitions')->willReturn([]);
        $config = new \AgentWork\Infrastructure\OpenAi\SessionConfiguration(new RuntimeProfile([]), $tools, null,
            new \AgentWork\Application\MissionVault($this->store, new \AgentWork\Infrastructure\OpenAi\AgentsClient($http, 'test')), $this->agents);
        $allowed = function (bool $unattended) use ($config, $c): array {
            $mission = $this->store->create('mission', (string) $this->workspace->getId()->getValue(), (string) $this->owner->getId()->getValue(), 'openai-' . (int) $unattended, ['collaborators' => [], 'attempt_id' => 'attempt_1',
                'authorization_mode' => AuthorizationMode::BYPASS, 'configuration' => ['agent_definition_id' => self::AGENT, 'mcp_connections' => [['id' => $this->id($c), 'name' => "L'Agence X"]], 'unattended' => $unattended,
                    'model' => 'gpt', 'instructions' => 'Travaille.', 'sources' => [], 'profile' => ['provider' => Provider::OPENAI, 'capabilities' => ['vaults' => true], 'environment' => ['type' => 'none']]]], status: 'queued');
            return $config->build($mission)['agent']['tools'][0]['allowed_tools'];
        };

        // Full access chosen by a person: the « ask » tool runs in their name.
        self::assertContains('ecrire', $allowed(false));
        // The same in a routine: left out, the others stay.
        self::assertNotContains('ecrire', $allowed(true));
        self::assertContains('lire', $allowed(true));
    }

    public function testOpenAiGetsTheServerAVaultAndOnlyTheToolsItMayRunWithoutAsking(): void
    {
        $c = $this->connection();
        $requests = [];
        $http = new MockHttpClient(function ($method, $url, $options) use (&$requests) {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $requests[] = [$method, $path, json_decode($options['body'] ?? '[]', true)];
            return new MockResponse($path === '/v1/vaults' ? '{"id":"vault_openai"}' : '{"id":"cred_1"}');
        });
        $tools = $this->createMock(\AgentWork\Application\MissionToolRegistryInterface::class);
        $tools->method('definitions')->willReturn([]);
        $config = new \AgentWork\Infrastructure\OpenAi\SessionConfiguration(new RuntimeProfile([]), $tools, null,
            new \AgentWork\Application\MissionVault($this->store, new \AgentWork\Infrastructure\OpenAi\AgentsClient($http, 'test')), $this->agents);
        $mission = $this->store->create('mission', (string) $this->workspace->getId()->getValue(), (string) $this->owner->getId()->getValue(), 'openai', ['collaborators' => [], 'attempt_id' => 'attempt_1',
            'authorization_mode' => AuthorizationMode::MANUAL, 'configuration' => ['agent_definition_id' => self::AGENT, 'mcp_connections' => [['id' => $this->id($c), 'name' => "L'Agence X"]],
                'model' => 'gpt', 'instructions' => 'Travaille.', 'sources' => [], 'profile' => ['provider' => Provider::OPENAI, 'capabilities' => ['vaults' => true], 'environment' => ['type' => 'none']]]], status: 'queued');

        $built = $config->build($mission);

        self::assertSame(['type' => 'mcp', 'server_label' => 'mcp_0', 'connection_origin' => 'service', 'allowed_tools' => ['chercher_capacites', 'lire'], 'required' => true,
            'transport' => ['type' => 'http', 'server_url' => self::URL]], $built['agent']['tools'][0]);
        self::assertSame(['vault_openai'], $built['vault_ids']);
        self::assertSame(['type' => 'static_bearer', 'mcp_server_url' => self::URL, 'token' => 'good-token-123456'], $requests[1][2]['auth']);
        self::assertStringNotContainsString('good-token-123456', json_encode($built, JSON_THROW_ON_ERROR));
    }

    /** @dataProvider openAiModes */
    public function testOpenAiCannotAskSoAskingToolsWaitForFullAccess(string $mode, array $expected): void
    {
        self::assertSame($expected, \AgentWork\Infrastructure\OpenAi\SessionConfiguration::allowedTools(
            ['lire' => 'allow', 'ecrire' => 'ask', 'purger' => 'block', 'chercher' => 'ask'], ['lire', 'chercher'], $mode));
    }

    public static function openAiModes(): array
    {
        return [
            'manual' => [AuthorizationMode::MANUAL, ['lire']],
            'auto' => [AuthorizationMode::AUTO, ['lire']],
            'plan' => [AuthorizationMode::PLAN, ['lire']],
            'bypass' => [AuthorizationMode::BYPASS, ['lire', 'ecrire', 'chercher']],
            'accept edits' => [AuthorizationMode::ACCEPT_EDITS, ['lire', 'ecrire', 'chercher']],
        ];
    }

    /** @dataProvider modes */
    public function testEachPolicyMeetsTheMissionsMode(string $mode, array $expected): void
    {
        $configs = Connections::toolConfigs(['lire' => 'allow', 'ecrire' => 'ask', 'purger' => 'block', 'chercher' => 'ask'], ['lire', 'chercher'], $mode);
        self::assertSame($expected, array_combine(array_column($configs, 'name'),
            array_map(fn ($c) => $c['enabled'] ? $c['permission_policy']['type'] : 'off', $configs)));
    }

    public static function modes(): array
    {
        return [
            'manual asks' => [AuthorizationMode::MANUAL, ['lire' => 'always_allow', 'ecrire' => 'always_ask', 'purger' => 'off', 'chercher' => 'always_ask']],
            'auto still asks a person' => [AuthorizationMode::AUTO, ['lire' => 'always_allow', 'ecrire' => 'always_ask', 'purger' => 'off', 'chercher' => 'always_ask']],
            'plan keeps read-only tools' => [AuthorizationMode::PLAN, ['lire' => 'always_allow', 'ecrire' => 'off', 'purger' => 'off', 'chercher' => 'always_ask']],
            'bypass never lifts a block' => [AuthorizationMode::BYPASS, ['lire' => 'always_allow', 'ecrire' => 'always_allow', 'purger' => 'off', 'chercher' => 'always_allow']],
            'accept edits' => [AuthorizationMode::ACCEPT_EDITS, ['lire' => 'always_allow', 'ecrire' => 'always_allow', 'purger' => 'off', 'chercher' => 'always_allow']],
        ];
    }

    public function testEveryTickChecksTheConnectionIsStillThereAndStillUsable(): void
    {
        $c = $this->connection();
        $mission = $this->mission([['id' => $this->id($c), 'name' => "L'Agence X"]]);
        $this->claude()->assertAccess($mission);

        $c->setStatus(Status::INACTIVE);
        $this->assertRevoked($mission, 'mcp_connection_revoked:' . $this->id($c));
        $c->setStatus(Status::ACTIVE);
        $c->getConnector()->setStatus(\Mcp\Domain\ValueObjects\Status::INACTIVE);
        $this->assertRevoked($mission, 'mcp_connection_revoked:' . $this->id($c));
        $c->getConnector()->setStatus(\Mcp\Domain\ValueObjects\Status::ACTIVE);
        $this->fixture->connections->remove($c);
        $this->assertRevoked($mission, 'mcp_connection_revoked:' . $this->id($c));
    }

    public function testAWithdrawnConnectionTakesItsTokenOutOfTheProviderAtOnce(): void
    {
        $c = $this->connection();
        $mission = $this->mission([['id' => $this->id($c), 'name' => "L'Agence X"]]);
        $this->claude()->mcp($mission);
        $this->fixture->connections->remove($c);
        $this->assertRevoked($mission, 'mcp_connection_revoked:' . $this->id($c));

        $this->claude()->dropWorkspaceCredentials($mission);
        $this->claude()->dropWorkspaceCredentials($mission);

        $deletes = array_values(array_filter($this->requests, fn ($r) => $r[0] === 'DELETE'));
        self::assertCount(1, $deletes);
        self::assertMatchesRegularExpression('#^/v1/vaults/vault_\d+/credentials/credential_\d+$#', $deletes[0][1]);
    }

    public function testAPersonsConnectionNeverServesASharedMission(): void
    {
        $c = $this->connection();
        $this->claude()->assertAccess($this->mission([['id' => $this->id($c), 'name' => 'x']]));
        $this->assertRevoked($this->mission([['id' => $this->id($c), 'name' => 'x']], collaborators: [(string) $this->other->getId()->getValue()]),
            'mcp_connection_audience_forbidden:' . $this->id($c));
    }

    public function testAnotherWorkspacesMissionCannotBorrowTheConnection(): void
    {
        $c = $this->connection();
        $this->assertRevoked($this->mission([['id' => $this->id($c), 'name' => 'x']], workspace: '019f50c7-4ab7-713a-8f0f-000000000002'), 'mcp_connection_revoked:' . $this->id($c));
        self::assertSame([], $this->requests);
    }

    public function testTheMissionThreadNamesTheConnectionAndWarnsWhenItCutsAnOutput(): void
    {
        $mission = ['payload' => ['configuration' => ['mcp_connections' => [['id' => 'x', 'name' => "L'Agence X"]]]]];
        self::assertSame("L'Agence X", ClaudeMissionRunner::serverLabel($mission, 'mcp_0'));
        self::assertSame('Claude', ClaudeMissionRunner::serverLabel($mission, 'external_0'));
        [, , $label, $detail] = MissionService::itemView(['type' => 'mcp_call', 'name' => 'lire', 'server_label' => "L'Agence X",
            'arguments' => ['id' => 'projets'], 'output' => str_repeat('a', 4000), 'output_length' => 9000]);
        self::assertSame("L'Agence X · lire", $label);
        self::assertStringStartsWith('{"id":"projets"}', $detail);
        self::assertStringEndsWith('… (9000 → 4000)', $detail);
    }

    private function assertRevoked(array $mission, string $reason): void
    {
        try {
            $this->claude()->assertAccess($mission);
            self::fail('still allowed');
        } catch (MissionException $e) {
            self::assertSame($reason, $e->reason);
        }
    }
}
