<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\WebResearch\FirecrawlWebResearchProvider;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;

final class FirecrawlWebResearchProviderTest extends TestCase
{
    public function testSearchSendsJsonToV2EndpointAndReadsCredits(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::once())
            ->method('sendRequest')
            ->with(self::callback(function (RequestInterface $request): bool {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

                return (string) $request->getUri() === 'https://api.firecrawl.dev/v2/search'
                    && $request->getHeaderLine('Authorization') === 'Bearer test-key'
                    && $body['query'] === 'test';
            }))
            ->willReturn($this->response('{"success":true,"data":{"web":[]},"creditsUsed":5,"id":"job-1"}'));

        $provider = new FirecrawlWebResearchProvider(
            $client,
            new RequestFactory(),
            new StreamFactory(),
            'firecrawl',
            'test-key'
        );

        $response = $provider->search(['query' => 'test']);

        self::assertSame(5, $response->creditsUsed);
        self::assertSame('job-1', $response->id);
    }

    public function testProviderErrorNeverLeaksResponseBody(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('sendRequest')->willReturn($this->response(
            '{"error":"secret upstream diagnostic"}',
            400,
        ));
        $provider = new FirecrawlWebResearchProvider(
            $client,
            new RequestFactory(),
            new StreamFactory(),
            'firecrawl',
            'test-key'
        );

        try {
            $provider->search(['query' => 'test']);
            self::fail('Provider failure expected.');
        } catch (WebResearchRequestException $error) {
            self::assertStringNotContainsString('secret upstream diagnostic', $error->getMessage());
            self::assertSame('Web research provider rejected the request.', $error->getMessage());
        }
    }

    public function testSearchCreditBoundUsesAndClampsRequestedResultLimit(): void
    {
        $provider = new FirecrawlWebResearchProvider(
            $this->createMock(ClientInterface::class),
            new RequestFactory(),
            new StreamFactory(),
            'firecrawl',
            'test-key',
        );

        self::assertSame(1, $provider->estimateMaximumCredits('search'));
        self::assertSame(25, $provider->estimateMaximumCredits('search', ['limit' => 25]));
        self::assertSame(100, $provider->estimateMaximumCredits('search', ['limit' => 500]));
    }

    public function testCrawlSendsIdempotencyKeyOnlyAsFirecrawlHeader(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::once())
            ->method('sendRequest')
            ->with(self::callback(static function (
                RequestInterface $request,
            ): bool {
                $body = json_decode(
                    (string) $request->getBody(),
                    true,
                    flags: JSON_THROW_ON_ERROR,
                );

                return array_key_exists(
                    'x-idempotency-key',
                    $request->getHeaders(),
                )
                    && $request->getHeaderLine('x-idempotency-key')
                        === 'crawl-request-42'
                    && !array_key_exists('idempotencyKey', $body)
                    && ($body['url'] ?? null)
                        === 'https://example.com';
            }))
            ->willReturn($this->response(
                '{"success":true,"id":"crawl-42","creditsUsed":1}',
            ));
        $provider = new FirecrawlWebResearchProvider(
            $client,
            new RequestFactory(),
            new StreamFactory(),
            'firecrawl',
            'test-key',
        );

        $provider->crawl([
            'url' => 'https://example.com',
            'idempotencyKey' => 'crawl-request-42',
        ]);
    }

    public function testTestEnvironmentMayUseOnlyALoopbackProvider(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::once())
            ->method('sendRequest')
            ->with(self::callback(static function (
                RequestInterface $request
            ): bool {
                return (string) $request->getUri()
                    === 'http://127.0.0.1:9089/v2/map';
            }))
            ->willReturn($this->response(
                '{"success":true,"data":{"links":[]},"creditsUsed":1}'
            ));
        $provider = new FirecrawlWebResearchProvider(
            $client,
            new RequestFactory(),
            new StreamFactory(),
            'firecrawl',
            'test-key',
            'test',
            'http://127.0.0.1:9089',
        );

        $provider->map(['url' => 'https://example.com']);
    }

    private function response(string $body, int $status = 200): ResponseInterface
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('getContents')->willReturn($body);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getBody')->willReturn($stream);

        return $response;
    }
}
