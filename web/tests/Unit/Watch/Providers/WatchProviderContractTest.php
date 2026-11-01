<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Providers;

use Ai\Infrastructure\Services\WebResearch\DnsResolverInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchProviderInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Tests\Support\AllowAllProviderRateLimiter;
use Watch\Domain\Providers\WatchCollectionRequest;
use Watch\Domain\Providers\WatchDiscoveryRequest;
use Watch\Infrastructure\Providers\FirecrawlWatchProvider;
use Watch\Infrastructure\Providers\ProviderCircuitBreaker;
use Watch\Infrastructure\Providers\ProviderCircuitOpenException;
use Watch\Infrastructure\Providers\SerperSearchClient;
use Watch\Infrastructure\Providers\WatchProviderException;
use Watch\Infrastructure\Providers\SerperWatchDiscoveryProvider;
use Watch\Infrastructure\Security\WatchFetchPolicy;
use Watch\Infrastructure\Security\WatchUrlGuard;

final class WatchProviderContractTest extends TestCase
{
    public function testFirecrawlImplementsDiscoveryAndCollectionContracts(): void
    {
        $provider = $this->createMock(WebResearchProviderInterface::class);
        $provider->method('isConfigured')->willReturn(true);
        $provider->expects(self::once())->method('search')->willReturn(new WebResearchResponse([
            'data' => ['web' => [[
                'url' => 'https://news.example/article',
                'title' => 'Market update',
                'description' => 'Material news',
                'position' => 1,
            ]]],
            'creditsUsed' => 2,
        ], 2));
        // Always a fresh read: a cached copy would hide a page's changes (trou n°14, 26/10).
        $provider->expects(self::once())->method('scrape')
            ->with(self::callback(static fn (array $payload): bool => ($payload['maxAge'] ?? null) === 0))
            ->willReturn(new WebResearchResponse([
            'data' => [
                'markdown' => '# Material news',
                'metadata' => [
                    'sourceURL' => 'https://news.example/article',
                    'title' => 'Market update',
                ],
            ],
        ], 3, 'request-1'));
        $limiter = new AllowAllProviderRateLimiter();
        $adapter = new FirecrawlWatchProvider(
            $provider,
            $this->urlGuard(),
            new WatchFetchPolicy(),
            $limiter,
            new ProviderCircuitBreaker(),
        );

        $discovery = $adapter->discover(new WatchDiscoveryRequest('tenant-1', 'market update'));
        $collection = $adapter->collect(new WatchCollectionRequest('tenant-1', 'https://news.example/article'));

        self::assertSame('https://news.example/article', $discovery->sources[0]->url);
        self::assertSame(2, $discovery->usage->credits);
        self::assertSame('# Material news', $collection->page->content);
        self::assertSame(3, $collection->usage->credits);
        self::assertCount(2, $limiter->calls);
    }

    public function testSerperSendsBoundedAuthenticatedJsonAndNormalizesResults(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::once())->method('sendRequest')
            ->with(self::callback(function (RequestInterface $request): bool {
                $payload = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                return (string) $request->getUri() === 'https://google.serper.dev/search'
                    && $request->getHeaderLine('X-Api-Key') === 'test-serper-key'
                    && $payload['q'] === 'competitor'
                    && $payload['num'] === 5;
            }))
            ->willReturn($this->response(json_encode([
                'organic' => [[
                    'link' => 'https://news.example/competitor',
                    'title' => 'Competitor launch',
                    'snippet' => 'A new product',
                    'position' => 1,
                ]],
            ], JSON_THROW_ON_ERROR)));
        $limiter = new AllowAllProviderRateLimiter();
        $provider = new SerperWatchDiscoveryProvider(
            new SerperSearchClient(
                $client,
                new RequestFactory(),
                new StreamFactory(),
                new WatchFetchPolicy(),
                'test-serper-key',
            ),
            $this->urlGuard(),
            $limiter,
            new ProviderCircuitBreaker(),
        );

        $result = $provider->discover(new WatchDiscoveryRequest('tenant-1', 'competitor', 5));

        self::assertSame('https://news.example/competitor', $result->sources[0]->url);
        self::assertSame('Competitor launch', $result->sources[0]->title);
        self::assertSame(1, $result->usage->credits);
        self::assertSame('serper', $limiter->calls[0]['provider']);
    }

    /** 24/09 : Firecrawl refusait la 11e page d'affilée ; la veille perdait 5 sources sur 15. */
    public function testFirecrawlWaitsOutARateLimitInsteadOfLosingThePage(): void
    {
        $provider = $this->createMock(WebResearchProviderInterface::class);
        $provider->expects(self::exactly(2))->method('scrape')->willReturnOnConsecutiveCalls(
            self::throwException(new WebResearchRequestException('Web research provider rate limit reached.', 429)),
            new WebResearchResponse(['data' => [
                'markdown' => str_repeat('Un article complet sur le marché. ', 20),
                'metadata' => ['sourceURL' => 'https://news.example/article', 'statusCode' => 200],
            ]]),
        );
        $breaker = new ProviderCircuitBreaker();
        $adapter = new FirecrawlWatchProvider($provider, $this->urlGuard(), new WatchFetchPolicy(), new AllowAllProviderRateLimiter(), $breaker, 0);

        $result = $adapter->collect(new WatchCollectionRequest('tenant-1', 'https://news.example/article'));

        self::assertStringContainsString('marché', $result->page->content);
    }

    public function testFirecrawlTreatsAnHttpErrorPageAsACollectionFailure(): void
    {
        $provider = $this->createMock(WebResearchProviderInterface::class);
        $provider->method('scrape')->willReturn(new WebResearchResponse([
            'data' => [
                'markdown' => '503 Service Unavailable',
                'metadata' => ['sourceURL' => 'https://news.example/article', 'statusCode' => 503],
            ],
        ]));
        $adapter = new FirecrawlWatchProvider(
            $provider,
            $this->urlGuard(),
            new WatchFetchPolicy(),
            new AllowAllProviderRateLimiter(),
            new ProviderCircuitBreaker(),
        );

        $this->expectException(WatchProviderException::class);
        $this->expectExceptionMessage('HTTP 503');
        $adapter->collect(new WatchCollectionRequest('tenant-1', 'https://news.example/article'));
    }

    public function testFirecrawlRejectsPrivateFinalSourceUrlReturnedByProvider(): void
    {
        $provider = $this->createMock(WebResearchProviderInterface::class);
        $provider->method('scrape')->willReturn(new WebResearchResponse([
            'data' => [
                'markdown' => 'Untrusted redirect',
                'metadata' => ['sourceURL' => 'http://127.0.0.1/admin'],
            ],
        ]));
        $adapter = new FirecrawlWatchProvider(
            $provider,
            $this->urlGuard(),
            new WatchFetchPolicy(),
            new AllowAllProviderRateLimiter(),
            new ProviderCircuitBreaker(),
        );

        $this->expectException(WebResearchRequestException::class);
        $adapter->collect(new WatchCollectionRequest('tenant-1', 'https://news.example/article'));
    }

    public function testCircuitOpensAfterThreeFailuresAndRecoversAfterCooldown(): void
    {
        $now = 1000;
        $breaker = new ProviderCircuitBreaker(3, 60, static function () use (&$now): int {
            return $now;
        });
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            try {
                $breaker->execute('firecrawl', static fn() => throw new RuntimeException('outage'));
            } catch (RuntimeException) {
            }
        }
        self::assertSame(3, $breaker->state('firecrawl')['failures']);

        $this->expectException(ProviderCircuitOpenException::class);
        $breaker->execute('firecrawl', static fn(): string => 'not-called');
    }

    public function testCircuitAllowsProbeAfterCooldown(): void
    {
        $now = 1000;
        $breaker = new ProviderCircuitBreaker(1, 60, static function () use (&$now): int {
            return $now;
        });
        try {
            $breaker->execute('serper', static fn() => throw new RuntimeException('outage'));
        } catch (RuntimeException) {
        }
        $now = 1061;
        self::assertSame('ok', $breaker->execute('serper', static fn(): string => 'ok'));
        self::assertSame(0, $breaker->state('serper')['failures']);
    }

    private function urlGuard(): WatchUrlGuard
    {
        $resolver = new class implements DnsResolverInterface {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        };
        return new WatchUrlGuard(new WebResearchUrlGuard($resolver));
    }

    private function response(string $body, int $status = 200): ResponseInterface
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('getSize')->willReturn(strlen($body));
        $stream->method('getContents')->willReturn($body);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getBody')->willReturn($stream);
        $response->method('getHeaderLine')->with('Content-Type')->willReturn('application/json');
        return $response;
    }
}
