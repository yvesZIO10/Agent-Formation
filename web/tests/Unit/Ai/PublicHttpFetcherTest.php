<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\WebResearch\DnsResolverInterface;
use Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PublicHttpFetcherTest extends TestCase
{
    public function testPinsValidatedAddressAndStreamsBoundedResponse(): void
    {
        $seenOptions = null;
        $client = new MockHttpClient(static function (
            string $method,
            string $url,
            array $options,
        ) use (&$seenOptions): MockResponse {
            $seenOptions = $options;
            return new MockResponse('safe body', [
                'response_headers' => ['content-type: text/plain'],
            ]);
        });
        $fetcher = new PublicHttpFetcher($client, $this->guard());

        $response = $fetcher->fetch('https://public.example/file.txt', 100);

        self::assertSame('safe body', $response->body);
        self::assertSame('text/plain', $response->contentType);
        self::assertSame(
            '93.184.216.34',
            $seenOptions['resolve']['public.example'] ?? null,
        );
        self::assertSame(0, $seenOptions['max_redirects']);
        self::assertSame(15.0, $seenOptions['timeout']);
        self::assertSame(15.0, $seenOptions['max_duration']);
    }

    public function testKeepsTheIdleTimeoutWhileAllowingABoundedLongTransfer(): void
    {
        $seenOptions = null;
        $client = new MockHttpClient(static function (
            string $method,
            string $url,
            array $options,
        ) use (&$seenOptions): MockResponse {
            $seenOptions = $options;
            return new MockResponse('safe body', [
                'response_headers' => ['content-type: text/plain'],
            ]);
        });
        $fetcher = new PublicHttpFetcher($client, $this->guard());

        $fetcher->fetch(
            'https://public.example/file.txt',
            100,
            maxDurationSeconds: 120,
        );

        self::assertSame(15.0, $seenOptions['timeout']);
        self::assertSame(120.0, $seenOptions['max_duration']);
    }

    public function testRejectsPrivateRedirectBeforeSecondRequest(): void
    {
        $client = new MockHttpClient([
            new MockResponse('', [
                'http_code' => 302,
                'response_headers' => ['location: http://127.0.0.1/internal'],
            ]),
        ]);
        $fetcher = new PublicHttpFetcher($client, $this->guard());

        $this->expectException(WebResearchRequestException::class);
        $fetcher->fetch('https://public.example/start');
    }

    public function testFallsBackToTheNextValidatedAddressAfterATransportFailure(): void
    {
        $attemptedAddresses = [];
        $client = new MockHttpClient(static function (
            string $method,
            string $url,
            array $options,
        ) use (&$attemptedAddresses): MockResponse {
            $attemptedAddresses[] = $options['resolve']['public.example'] ?? null;

            if (count($attemptedAddresses) === 1) {
                throw new TransportException('The IPv4 route is unavailable.');
            }

            return new MockResponse('safe body', [
                'response_headers' => ['content-type: text/plain'],
            ]);
        });
        $fetcher = new PublicHttpFetcher($client, $this->guard([
            '93.184.216.34',
            '64:ff9b::5db8:d822',
        ]));

        $response = $fetcher->fetch('https://public.example/file.txt', 100);

        self::assertSame('safe body', $response->body);
        self::assertSame([
            '93.184.216.34',
            '64:ff9b::5db8:d822',
        ], $attemptedAddresses);
    }

    public function testRejectsOversizedStreamingBody(): void
    {
        $client = new MockHttpClient(new MockResponse(str_repeat('x', 101)));
        $fetcher = new PublicHttpFetcher($client, $this->guard());

        $this->expectException(WebResearchRequestException::class);
        $fetcher->fetch('https://public.example/large', 100);
    }

    /** @param list<string> $addresses */
    private function guard(array $addresses = ['93.184.216.34']): WebResearchUrlGuard
    {
        $resolver = new class ($addresses) implements DnsResolverInterface {
            /** @param list<string> $addresses */
            public function __construct(private array $addresses)
            {
            }

            public function resolve(string $host): array
            {
                return $host === 'public.example'
                    ? $this->addresses
                    : [];
            }
        };

        return new WebResearchUrlGuard($resolver);
    }
}
