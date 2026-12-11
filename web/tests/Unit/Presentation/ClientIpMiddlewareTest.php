<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use InvalidArgumentException;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Middlewares\ClientIpMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class ClientIpMiddlewareTest extends TestCase
{
    public function testForwardingHeaderIsIgnoredWithoutTrustedProxy(): void
    {
        self::assertSame(
            '203.0.113.10',
            $this->resolveIp(
                new ClientIpMiddleware([]),
                '203.0.113.10',
                '198.51.100.25'
            )
        );
    }

    public function testForwardingHeaderIsAcceptedFromExactTrustedProxy(): void
    {
        self::assertSame(
            '198.51.100.25',
            $this->resolveIp(
                new ClientIpMiddleware(['203.0.113.10']),
                '203.0.113.10',
                '198.51.100.25'
            )
        );
    }

    /** @dataProvider trustedNetworkProvider */
    public function testIpv4AndIpv6TrustedProxyNetworks(
        string $network,
        string $proxy,
        string $client,
    ): void {
        self::assertSame(
            $client,
            $this->resolveIp(
                new ClientIpMiddleware([$network]),
                $proxy,
                $client
            )
        );
    }

    public function testOnlyTheRightMostUntrustedForwardedForHopIsBelieved(): void
    {
        // The proxy rewrites X-Forwarded-For only: Forwarded and the like, and
        // the hops left of the one it wrote, are whatever the client sent.
        self::assertSame(
            '198.51.100.25',
            $this->resolveIp(
                new ClientIpMiddleware(['203.0.113.0/24']),
                '203.0.113.10',
                [
                    'Forwarded' => 'for=192.0.2.66',
                    'Client-Ip' => '192.0.2.67',
                    'X-Cluster-Client-Ip' => '192.0.2.68',
                    'X-Forwarded-For' => '192.0.2.69, 198.51.100.25, 203.0.113.11',
                ]
            )
        );
    }

    public function testForwardedHeaderFromTrustedProxyIsIgnored(): void
    {
        self::assertSame(
            '203.0.113.10',
            $this->resolveIp(
                new ClientIpMiddleware(['203.0.113.10']),
                '203.0.113.10',
                ['Forwarded' => 'for=192.0.2.66', 'Client-Ip' => '192.0.2.67']
            )
        );
    }

    public function testUnreadableProxyHopIsNotSkippedForAClientHop(): void
    {
        self::assertSame(
            '203.0.113.10',
            $this->resolveIp(
                new ClientIpMiddleware(['203.0.113.10']),
                '203.0.113.10',
                '192.0.2.69, not-an-ip'
            )
        );
    }

    public function testInvalidProxyConfigurationFailsClosed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ClientIpMiddleware(['not-a-network']);
    }

    public static function trustedNetworkProvider(): array
    {
        return [
            'IPv4' => ['203.0.113.0/24', '203.0.113.200', '198.51.100.25'],
            'IPv6' => ['2001:db8:1234::/48', '2001:db8:1234::10', '2001:db8:ffff::25'],
        ];
    }

    /** @param string|array<string,string> $forwarded X-Forwarded-For, or headers */
    private function resolveIp(
        ClientIpMiddleware $middleware,
        string $remoteAddress,
        string|array $forwarded,
    ): ?string {
        $captured = (object) ['ip' => null];
        $handler = new class ($captured) implements RequestHandlerInterface {
            public function __construct(private object $captured)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->captured->ip = $request->getAttribute(
                    ClientIpMiddleware::class
                );
                return new EmptyResponse();
            }
        };

        $request = new ServerRequest(
            ['REMOTE_ADDR' => $remoteAddress],
            body: 'php://memory'
        );
        foreach (is_string($forwarded) ? ['X-Forwarded-For' => $forwarded] : $forwarded as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        $middleware->process($request, $handler);

        return $captured->ip;
    }
}
