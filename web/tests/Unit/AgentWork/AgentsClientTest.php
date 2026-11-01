<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use AgentWork\Domain\MissionException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
final class AgentsClientTest extends TestCase
{
    public function testEmpty204EventResultIsSuccessAndCarriesDurableKey(): void
    {
        $response = new MockResponse('', ['http_code' => 204]);
        $http = new MockHttpClient(function ($method, $url, $options) use ($response) {
            self::assertSame('POST', $method); self::assertSame('https://api.openai.com/v1/agents/sessions/s_1/events', $url);
            // En en-tête : dans le corps, l'Agents API refuse toute la requête
            // (« Unknown parameter: 'idempotency_key' », constaté le 16/09/2026).
            self::assertContains('Idempotency-Key: command-1', $options['headers']);
            self::assertArrayNotHasKey('idempotency_key', json_decode($options['body'], true));
            self::assertSame(0, $options['max_redirects']); return $response;
        });
        (new AgentsClient($http, 'test-key'))->events('s_1', [['type' => 'agent.session.input.cancel']], 'command-1');
    }
    public function testCreationDoesNotSubmitInitialInput(): void
    {
        $http = new MockHttpClient(function ($method, $url, $options) {
            $body = json_decode($options['body'], true); self::assertArrayNotHasKey('input', $body);
            self::assertSame('mission-1', $body['metadata']['avatawork_mission']);
            return new MockResponse('{"id":"s_1"}');
        });
        self::assertSame('s_1', (new AgentsClient($http, 'test-key'))->createSession(['agent' => ['model' => 'x'], 'environment' => ['type' => 'none']], 'mission-1', 'ws')['id']);
    }
    public function testHttpErrorsDoNotLeakProviderContentOrRetryMutation(): void
    {
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls) { ++$calls; return new MockResponse('secret-content', ['http_code' => 429]); });
        try { (new AgentsClient($http, 'test-key'))->request('POST', '/agents/sessions', []); self::fail(); }
        catch (MissionException $e) { self::assertSame('agents_http_429', $e->reason); }
        self::assertSame(1, $calls);
    }
    public function testTheProviderRefusalIsKeptForOperationsWithoutChangingTheReason(): void
    {
        $http = new MockHttpClient(new MockResponse('{"error":{"message":"Unknown parameter: \'x\'."}}', ['http_code' => 400]));
        try { (new AgentsClient($http, 'test-key'))->request('POST', '/agents/sessions', []); self::fail(); }
        catch (MissionException $e) {
            self::assertSame('agents_http_400', $e->reason);
            self::assertSame("Unknown parameter: 'x'.", $e->detail);
        }
    }
    public function testPaginationRestoresAllPages(): void
    {
        $http = new MockHttpClient([new MockResponse('{"data":[{"id":"a"}],"has_more":true,"last_id":"a"}'), new MockResponse('{"data":[{"id":"b"}],"has_more":false}')]);
        self::assertSame([['id' => 'a'], ['id' => 'b']], iterator_to_array((new AgentsClient($http, 'test-key'))->pages('/agents/sessions'), false));
    }
    public function testArbitraryOriginIsRejected(): void
    {
        $this->expectExceptionMessage('invalid_provider_path'); (new AgentsClient(new MockHttpClient(), 'test-key'))->request('GET', '//attacker.example/path');
    }
    public function testIntegrationKeyEnablesAgentClient(): void
    {
        self::assertTrue((new AgentsClient(new MockHttpClient(), null, 'integration-key'))->configured());
    }
}
