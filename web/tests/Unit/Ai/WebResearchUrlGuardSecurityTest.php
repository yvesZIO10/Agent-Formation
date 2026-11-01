<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\WebResearch\DnsResolverInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use PHPUnit\Framework\TestCase;

final class WebResearchUrlGuardSecurityTest extends TestCase
{
    /** @dataProvider rejectedUrls */
    public function testRejectsUnsafeUrls(string $url): void
    {
        $guard = new WebResearchUrlGuard($this->resolver([
            'example.test' => ['93.184.216.34'],
        ]));

        $this->expectException(WebResearchRequestException::class);
        $guard->validate($url);
    }

    /** @return iterable<string,array{string}> */
    public static function rejectedUrls(): iterable
    {
        yield 'localhost' => ['http://localhost/admin'];
        yield 'ipv4 loopback' => ['http://127.0.0.1/'];
        yield 'ipv6 loopback' => ['http://[::1]/'];
        yield 'cloud metadata' => ['http://169.254.169.254/latest/meta-data'];
        yield 'cloud metadata cgnat' => ['http://100.100.100.200/latest/meta-data'];
        yield 'carrier grade nat' => ['http://100.64.0.1/'];
        yield 'benchmark network' => ['http://198.18.0.1/'];
        yield 'ipv4 multicast' => ['http://224.0.0.1/'];
        yield 'ipv4 reserved' => ['http://240.0.0.1/'];
        yield 'ipv4 mapped loopback' => ['http://[::ffff:127.0.0.1]/'];
        yield 'ipv4 mapped metadata' => [
            'http://[::ffff:169.254.169.254]/latest/meta-data',
        ];
        yield 'ipv4 compatible private' => ['http://[::10.0.0.1]/'];
        yield 'nat64 translation' => ['http://[64:ff9b::a00:1]/'];
        yield 'six to four' => ['http://[2002:0a00:0001::]/'];
        yield 'teredo' => ['http://[2001:0000:4136:e378::]/'];
        yield 'site local' => ['http://[fec0::1]/'];
        yield 'ipv6 multicast' => ['http://[ff02::1]/'];
        yield 'credentials' => ['https://user:secret@example.test/'];
        yield 'custom port' => ['https://example.test:8080/'];
        yield 'file scheme' => ['file:///etc/passwd'];
    }

    public function testRejectsHostWhenAnyDnsAddressIsPrivate(): void
    {
        $guard = new WebResearchUrlGuard($this->resolver([
            'mixed.example' => ['93.184.216.34', '10.0.0.8'],
        ]));

        $this->expectException(WebResearchRequestException::class);
        $guard->validate('https://mixed.example/path');
    }

    /** @dataProvider rejectedResolvedAddresses */
    public function testRejectsSpecialAddressReturnedByDns(string $ip): void
    {
        $guard = new WebResearchUrlGuard($this->resolver([
            'mixed.example' => ['93.184.216.34', $ip],
        ]));

        $this->expectException(WebResearchRequestException::class);
        $guard->validate('https://mixed.example/path');
    }

    /** @return iterable<string,array{string}> */
    public static function rejectedResolvedAddresses(): iterable
    {
        yield 'mapped metadata' => ['::ffff:169.254.169.254'];
        yield 'cgnat metadata' => ['100.100.100.200'];
        yield 'nat64 private' => ['64:ff9b::a00:1'];
        yield 'six to four private' => ['2002:0a00:0001::'];
        yield 'multicast' => ['ff02::1'];
    }

    public function testNormalizesAndPinsPublicHost(): void
    {
        $guard = new WebResearchUrlGuard($this->resolver([
            'public.example' => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'],
        ]));

        $validated = $guard->validate(
            'HTTPS://public.example:443/path?q=1#not-sent'
        );

        self::assertSame('https://public.example:443/path?q=1', $validated->url);
        self::assertSame('public.example', $validated->host);
        self::assertSame('93.184.216.34', $validated->ips[0]);
    }

    /** @param array<string,list<string>> $records */
    private function resolver(array $records): DnsResolverInterface
    {
        return new class ($records) implements DnsResolverInterface {
            /** @param array<string,list<string>> $records */
            public function __construct(private array $records)
            {
            }

            public function resolve(string $host): array
            {
                return $this->records[$host] ?? [];
            }
        };
    }
}
