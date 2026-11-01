<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Application\MissionBilling;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Anthropic\{ManagedAgentsClient, Resources, Outbox, DreamExecution};
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\{MockHttpClient, Response\MockResponse};
final class AnthropicReliabilityTest extends TestCase
{
    private MissionStore $store;
    private array $mission;
    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $this->store = new MissionStore($db);
        $this->mission = $this->store->create('mission', 'workspace', 'owner', 'm', ['attempt_id' => 'attempt', 'session_id' => 's_1']);
    }
    public function testCostEvidenceCannotCrossAttemptsOrReplaceMeasuredUsage(): void
    {
        $mission = ['payload' => ['configuration' => ['provider' => \AgentWork\Domain\Provider::ANTHROPIC], 'attempt_id' => 'a', 'provider_execution_status' => 'idle', 'error' => 'usage_pending']];
        $mission = \AgentWork\Application\ProviderCostReconciliation::record($mission, 4.5, 'Invoice session s1', 'admin');
        self::assertSame(4.5, \AgentWork\Application\ProviderCostReconciliation::quote($mission, null));
        self::assertSame(6.0, \AgentWork\Application\ProviderCostReconciliation::quote($mission, 6.0));
        $mission['payload']['attempt_id'] = 'b';
        self::assertNull(\AgentWork\Application\ProviderCostReconciliation::quote($mission, null));
        $mission['payload']['provider_execution_status'] = 'running';
        $this->expectExceptionMessage('stopped_attempt_cost_reconciliation_required');
        \AgentWork\Application\ProviderCostReconciliation::record($mission, 1, 'Invoice', 'admin');
    }
    public function testPluginDiagnosticRejectsEmptyAndMalformedComponents(): void
    {
        foreach ([['name' => 'Empty'], ['skills' => 'wrong'], ['mcp' => [['connection_id' => 'approved', 'tools' => ['lookup']]]], ['hooks' => []]] as $input) {
            self::assertFalse(\AgentWork\Infrastructure\Anthropic\PluginImport::inspect($input)['complete']);
        }
    }
    public function testClaudePluginCanBePublishedWithoutAnOpenAiZip(): void
    {
        [$admin] = \Tests\Support\Fixtures::userAndWorkspace(); $admin->setRole(\User\Domain\ValueObjects\Role::ADMIN);
        $service = new \AgentWork\Application\RuntimeComponents($this->store);
        $definition = ['provider' => \AgentWork\Domain\Provider::ANTHROPIC, 'integrity' => 'sha256:fixture',
            'skills' => [['type' => 'custom', 'skill_id' => 'skill_1', 'version' => 'version_1']]];
        $draft = $service->change($admin, ['action' => 'draft', 'kind' => 'plugin', 'name' => 'Claude tools', 'version' => '1', 'definition' => $definition], 'claude-plugin');
        self::assertSame('draft', $draft['status']);
        $profile = $service->apply(['provider' => \AgentWork\Domain\Provider::ANTHROPIC, 'environment' => ['type' => 'anthropic_hosted']], [['kind' => 'plugin', 'definition' => $definition]]);
        self::assertSame($definition['skills'], $profile['anthropic']['skills']);
        self::assertArrayNotHasKey('external_mcp', $profile['anthropic']);
        $this->expectExceptionMessage('dependency_setup_requires_environment_image');
        $service->apply(['provider' => \AgentWork\Domain\Provider::ANTHROPIC, 'environment' => ['type' => 'anthropic_hosted', 'environment_id' => 'env_existing']], [['kind' => 'dependency', 'definition' => ['packages' => ['python' => ['pandas']]]]]);
    }
    public function testReservationReplayCannotIncreaseBudgetTwice(): void
    {
        $mission = ['payload' => ['credit_cap' => 10, 'reservations' => []]];
        $once = MissionBilling::grow($mission, 'r1', 5);
        self::assertSame($once, MissionBilling::grow($once, 'r1', 5));
        self::assertSame(15.0, $once['payload']['credit_cap']);
        $this->expectExceptionMessage('reservation_amount_mismatch');
        MissionBilling::grow($once, 'r1', 6);
    }
    public function testCreationLostResponseReconcilesByUniqueOwnershipName(): void
    {
        $posts = 0; $remote = null;
        $client = new ManagedAgentsClient(new MockHttpClient(function ($method, $url, $options) use (&$posts, &$remote) {
            if ($method === 'POST') {
                ++$posts; $body = json_decode($options['body'], true); $remote = ['id' => 'agent_1', 'version' => 1, 'name' => $body['name']];
                return new MockResponse('', ['http_code' => 503]);
            }
            return new MockResponse(json_encode(['data' => [$remote], 'has_more' => false]));
        }), 'key');
        $resources = new Resources($this->store, $client);
        try { $resources->ensure($this->mission, 'agent', '/agents', ['model' => 'test'], 'coordinator'); self::fail(); } catch (MissionException $e) { self::assertSame('anthropic_http_503', $e->reason); }
        self::assertSame('agent_1', $resources->ensure($this->mission, 'agent', '/agents', ['model' => 'test'], 'coordinator')['id']);
        self::assertSame(1, $posts);
    }
    public function testACutUploadThatNeverLandedIsSentAgain(): void
    {
        // 23/09 : délai dépassé en envoyant une musique sur une connexion lente ;
        // chaque reprise butait ensuite sur « réconciliation requise ».
        $posts = 0;
        $client = new ManagedAgentsClient(new MockHttpClient(function ($method) use (&$posts) {
            if ($method === 'GET') { return new MockResponse('{"data":[],"has_more":false}'); }
            return ++$posts === 1 ? new MockResponse('', ['error' => 'Idle timeout reached']) : new MockResponse('{"id":"file_1"}');
        }), 'key');
        $resources = new Resources($this->store, $client);
        try { $resources->upload($this->mission, 'musique.wav', 'bytes'); self::fail(); } catch (\Throwable) {}
        self::assertSame('file_1', $resources->upload($this->mission, 'musique.wav', 'bytes'));
        self::assertSame(2, $posts);
    }
    public function testDefiniteRefusalCanRetryButUnknownCreationCannot(): void
    {
        $posts = 0;
        $client = new ManagedAgentsClient(new MockHttpClient(function ($method) use (&$posts) {
            self::assertSame('POST', $method); ++$posts;
            return $posts === 1 ? new MockResponse('', ['http_code' => 401]) : new MockResponse('{"id":"agent_1","version":1}');
        }), 'key');
        $resources = new Resources($this->store, $client);
        try { $resources->ensure($this->mission, 'agent', '/agents', [], 'test'); self::fail(); } catch (MissionException) {}
        self::assertSame('agent_1', $resources->ensure($this->mission, 'agent', '/agents', [], 'test')['id']);
        self::assertSame(2, $posts);
        self::assertFalse(ManagedAgentsClient::rejected(new MissionException('anthropic_timeout')));
        self::assertFalse(ManagedAgentsClient::rejected(new MissionException('anthropic_http_500')));
    }
    public function testLeaseLostBeforeSendingLeavesTheCreationRetryable(): void
    {
        $client = new ManagedAgentsClient(new MockHttpClient(fn () => new MockResponse('{"id":"env_1"}')), 'key');
        $resources = new Resources($this->store, $client);
        $client->guard(fn () => throw new MissionException('mission_lease_lost'));
        try { $resources->ensure($this->mission, 'environment', '/environments', [], 'sandbox'); self::fail(); } catch (MissionException) {}
        $client->guard(null);
        self::assertSame('env_1', $resources->ensure($this->mission, 'environment', '/environments', [], 'sandbox')['id']);
    }
    public function testOutboxRecoversAcceptedEventWithoutPostingAgain(): void
    {
        $events = [['id' => 'old', 'type' => 'user.message', 'content' => 'hello']]; $posts = 0;
        $client = new ManagedAgentsClient(new MockHttpClient(function ($method, $url, $options) use (&$events, &$posts) {
            if ($method === 'POST') { ++$posts; $events[] = ['id' => 'new'] + json_decode($options['body'], true)['events'][0]; return new MockResponse('', ['http_code' => 503]); }
            return new MockResponse(json_encode(['data' => $events, 'has_more' => false]));
        }), 'key');
        $outbox = new Outbox($this->store, $client);
        try { $outbox->send($this->mission, ['type' => 'user.message', 'content' => 'hello'], 'message'); self::fail(); } catch (MissionException) {}
        $outbox->send($this->mission, ['type' => 'user.message', 'content' => 'hello'], 'message');
        $outbox->send($this->mission, ['type' => 'user.message', 'content' => 'hello'], 'message');
        self::assertSame(1, $posts);
    }
    public function testASendThatNeverArrivedIsResentOnceARequestCannotStillBeOnItsWay(): void
    {
        // t19, 02/10: a tool result whose POST was cut off was looked for, never found, and the work blocked for good.
        $events = [['id' => 'old', 'type' => 'user.message', 'content' => 'hello']]; $posts = 0; $lost = true;
        $client = new ManagedAgentsClient(new MockHttpClient(function ($method, $url, $options) use (&$events, &$posts, &$lost) {
            if ($method === 'POST') {
                ++$posts;
                if ($lost) { $lost = false; return new MockResponse('', ['http_code' => 503]); }
                $events[] = ['id' => 'new'] + json_decode($options['body'], true)['events'][0];
                return new MockResponse('{"data":[]}');
            }
            return new MockResponse(json_encode(['data' => $events, 'has_more' => false]));
        }), 'key');
        $outbox = new Outbox($this->store, $client);
        $result = ['type' => 'user.custom_tool_result', 'custom_tool_use_id' => 'sevt_1', 'content' => [['type' => 'text', 'text' => '{}']]];
        try { $outbox->send($this->mission, $result, 'result'); self::fail(); } catch (MissionException) {}
        // Too soon to tell: the request might still land. Nothing is sent, the work only waits.
        try { $outbox->send($this->mission, $result, 'result'); self::fail(); } catch (MissionException $e) { self::assertSame('provider_command_unconfirmed', $e->reason); }
        self::assertSame(1, $posts);
        // Two minutes on, still absent: it never got there, it is sent again, once.
        $row = $this->store->byKey('provider_command', $this->mission['workspace_id'], $this->mission['payload']['attempt_id'] . ':result');
        $row['payload']['started_at'] = time() - Outbox::RESEND_AFTER - 1; $this->store->save($row);
        $outbox->send($this->mission, $result, 'result');
        $outbox->send($this->mission, $result, 'result');
        self::assertSame(2, $posts);
    }
    public function testDreamCostRequiresEveryCounterAndDoesNotAddSubtotals(): void
    {
        $usage = ['input_tokens' => 1, 'output_tokens' => 2, 'cache_read_input_tokens' => 3, 'cache_creation_input_tokens' => 4];
        $rates = ['input' => 2, 'output' => 3, 'cached_input' => 4, 'dream_cache_write' => 5];
        self::assertSame(40.0, DreamExecution::cost($usage, $rates));
        unset($usage['cache_creation_input_tokens']); self::assertNull(DreamExecution::cost($usage, $rates));
    }
    public function testWebhookReplayIsDeduplicatedAndForgedSignatureRejected(): void
    {
        $old = $_ENV['AGENT_WORK_ANTHROPIC_WEBHOOK_SECRET'] ?? null;
        $secret = str_repeat('w', 32); $_ENV['AGENT_WORK_ANTHROPIC_WEBHOOK_SECRET'] = 'whsec_' . base64_encode($secret);
        try {
            $body = json_encode(['id' => 'event_1', 'type' => 'event', 'data' => ['type' => 'session.status_idled', 'id' => 'sesn_1']]);
            $stamp = (string) time();
            $request = (new \Laminas\Diactoros\ServerRequest())->withBody(new \Laminas\Diactoros\Stream('php://temp', 'w+b'))->withMethod('POST')->withHeader('webhook-id', 'event_1')->withHeader('webhook-timestamp', $stamp)
                ->withHeader('webhook-signature', 'v1,' . base64_encode(hash_hmac('sha256', 'event_1.' . $stamp . '.' . $body, $secret, true)));
            $request->getBody()->write($body); $request->getBody()->rewind();
            $handler = new \AgentWork\Infrastructure\Http\ClaudeWebhookRequestHandler($this->store);
            self::assertSame(202, $handler->handle($request)->getStatusCode());
            $request->getBody()->rewind(); self::assertSame(202, $handler->handle($request)->getStatusCode());
            self::assertCount(1, $this->store->list('inbox', 'provider'));
            $request->getBody()->rewind(); self::assertSame(403, $handler->handle($request->withHeader('webhook-signature', 'v1,' . base64_encode(str_repeat('x', 32))))->getStatusCode());
            self::assertCount(1, $this->store->list('inbox', 'provider'));
        } finally { if ($old === null) unset($_ENV['AGENT_WORK_ANTHROPIC_WEBHOOK_SECRET']); else $_ENV['AGENT_WORK_ANTHROPIC_WEBHOOK_SECRET'] = $old; }
    }
}
