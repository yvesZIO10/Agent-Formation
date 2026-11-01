<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Domain\{MissionException, Provider};
use AgentWork\Infrastructure\Anthropic\{ManagedAgentsClient, Usage, Profile};
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\{MockHttpClient, Response\MockResponse};
final class AnthropicClientTest extends TestCase
{
    public function testMemoryAndSessionBetaHeadersAreMutuallyExclusive(): void
    {
        self::assertSame('agent-memory-2026-07-22', ManagedAgentsClient::headers('/memory_stores/m_1/memories')['anthropic-beta']);
        self::assertSame('managed-agents-2026-04-01', ManagedAgentsClient::headers('/sessions/s_1')['anthropic-beta']);
        self::assertStringContainsString('dreaming-2026-04-21', ManagedAgentsClient::headers('/dreams')['anthropic-beta']);
    }
    public function testLegacyProviderAndMappingRemainOpenAi(): void
    {
        self::assertSame(Provider::OPENAI, Provider::mission(['payload' => ['configuration' => ['model' => 'claude-alias']]]));
        self::assertSame('s_1', Provider::resourceKey(Provider::OPENAI, 's_1'));
        self::assertNotSame('s_1', Provider::resourceKey(Provider::ANTHROPIC, 's_1'));
    }
    public function testFixedOriginAndCursorPagination(): void
    {
        $calls = [];
        $client = new ManagedAgentsClient(new MockHttpClient(function ($method, $url, $options) use (&$calls) {
            $calls[] = [$method, $url, $options];
            return new MockResponse(count($calls) === 1 ? '{"data":[{"id":"a"}],"next_page":"cursor"}' : '{"data":[{"id":"b"}],"next_page":null}');
        }), 'test-key');
        self::assertSame(['a', 'b'], array_column(iterator_to_array($client->pages('/sessions')), 'id'));
        self::assertStringStartsWith('https://api.anthropic.com/v1/sessions', $calls[0][1]);
        self::assertStringContainsString('page=cursor', $calls[1][1]);
        self::assertSame(0, $calls[0][2]['max_redirects']);
    }
    public function testAnEmptyAccountIsAUsageLimitThatStopsTheWork(): void
    {
        // t23 : réponse réelle du 28/09 à la création d'une session.
        $client = new ManagedAgentsClient(new MockHttpClient(fn () => new MockResponse(
            '{"type":"error","error":{"type":"invalid_request_error","message":"Your credit balance is too low to access the Anthropic API."}}',
            ['http_code' => 400],
        )), 'test');
        try { $client->request('POST', '/sessions', []); self::fail(); }
        catch (MissionException $error) {
            self::assertSame('usage_limit_exceeded', $error->reason);
            self::assertTrue(ManagedAgentsClient::rejected($error));
        }
        // Any other 400 keeps its code and never its words.
        $client = new ManagedAgentsClient(new MockHttpClient(fn () => new MockResponse('{"error":{"message":"bad field"}}', ['http_code' => 400])), 'test');
        $this->expectExceptionMessage('anthropic_http_400');
        $client->request('POST', '/sessions', []);
    }
    public function testAnUploadGetsTheTimeItsFileNeedsAndKeepsTheRunAlive(): void
    {
        // 01/10: Symfony's idle timeout counts only bytes received, and an upload receives none until it is sent.
        $seen = null;
        $client = new ManagedAgentsClient(new MockHttpClient(function ($method, $url, $options) use (&$seen) {
            $seen = $options;
            return new MockResponse('{"id":"file_1"}');
        }), 'test');
        $beats = 0;
        $client->guard(function () use (&$beats) { ++$beats; });
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, str_repeat('x', 26 * 1024 * 1024)); rewind($stream);

        self::assertSame('file_1', $client->upload($stream, 'video.mp4')['id']);
        self::assertEquals([279, 279], [$seen['timeout'], $seen['max_duration']]);
        self::assertSame(120, ManagedAgentsClient::uploadSeconds(1000));
        // Once before sending, once as the transfer progresses; then no more than every ten seconds.
        self::assertSame(2, $beats, 'the lease and heartbeat are renewed while sending');
        ($seen['on_progress'])(0, 0, []);
        self::assertSame(2, $beats);
    }

    public function testRepeatedCursorDoesNotLoop(): void
    {
        $client = new ManagedAgentsClient(new MockHttpClient(fn () => new MockResponse('{"data":[],"next_page":"same"}')), 'test');
        $this->expectException(MissionException::class); $this->expectExceptionMessage('provider_pagination_stalled');
        iterator_to_array($client->pages('/sessions'));
    }
    public function testNoImplicitRetryOrRefusalBodyDisclosure(): void
    {
        $calls = 0;
        $client = new ManagedAgentsClient(new MockHttpClient(function () use (&$calls) { ++$calls; return new MockResponse('{"error":{"message":"secret"}}', ['http_code' => 503]); }), 'test');
        try { $client->request('POST', '/sessions', []); self::fail('Expected refusal'); }
        catch (MissionException $error) { self::assertSame('anthropic_http_503', $error->reason); self::assertStringNotContainsString('secret', $error->getMessage()); }
        self::assertSame(1, $calls);
    }
    public function testRejectsNetworkPathEscape(): void
    {
        $client = new ManagedAgentsClient(new MockHttpClient(fn () => self::fail('No request permitted')), 'test');
        $this->expectException(MissionException::class);
        $client->request('GET', '/sessions/../vaults');
    }
    public function testMixedModelAuthoritativeCostIsNotAddedToTokenTotals(): void
    {
        $usage = ['list_cost' => ['amount' => '187', 'currency' => 'USD'], 'input_tokens' => 100000, 'active_seconds' => 3600];
        self::assertEqualsWithDelta(18.7, Usage::quote($usage, ['credits_per_usd' => 10, 'input' => 500]), 0.00001);
        self::assertNull(Usage::quote(['list_cost' => ['amount' => '1.87', 'currency' => 'USD']], ['credits_per_usd' => 10]));
        self::assertNull(Usage::quote(null, []));
        self::assertNull(Usage::quote(['input_tokens' => 0], ['input' => 0]));
    }
    public function testCacheCountersAreDisjointAndRuntimeUsesSeconds(): void
    {
        $usage = ['input_tokens' => 2, 'output_tokens' => 3, 'cache_read_input_tokens' => 4,
            'cache_creation' => ['ephemeral_5m_input_tokens' => 5, 'ephemeral_1h_input_tokens' => 6],
            'active_seconds' => 7, 'server_tool_use' => ['web_search_requests' => 8]];
        $rates = array_fill_keys(['input','output','cached_input','cache_write_5m','cache_write_1h','runtime_second','web_search'], 1);
        self::assertSame(35.0, Usage::quote($usage, $rates));
    }
    public function testBudgetIsBoundToReservedCredits(): void
    {
        $m = ['payload' => ['credit_cap' => 100, 'charged_base' => 20, 'tool_committed_credits' => 10,
            'configuration' => ['profile' => ['credits' => ['credits_per_usd' => 10]]]]];
        // 70 crédits restants = 700 ¢, moins un tour de marge (20 ¢) : Claude finit son tour sous le plafond.
        self::assertSame('680', Profile::budget($m)['max_list_cost']['amount']);
    }
    public function testIntegrationKeyEnablesManagedAgentsClient(): void
    {
        self::assertTrue((new ManagedAgentsClient(new MockHttpClient(), null, 'integration-key'))->configured());
    }
}
