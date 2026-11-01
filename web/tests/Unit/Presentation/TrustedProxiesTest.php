<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Presentation\Security\TrustedProxies;

final class TrustedProxiesTest extends TestCase
{
    public function testEmptyConfigurationTrustsNobody(): void
    {
        $proxies = new TrustedProxies([]);

        self::assertTrue($proxies->isEmpty());
        self::assertFalse($proxies->trusts('127.0.0.1'));
        self::assertFalse($proxies->trusts('10.0.0.1'));
    }

    /**
     * @dataProvider peers
     */
    public function testExactAddressesAndNetworksAreMatched(string $peer, bool $expected): void
    {
        $proxies = new TrustedProxies(['203.0.113.10', ' 10.0.0.0/8 ', '2001:db8::/32', '']);

        self::assertSame($expected, $proxies->trusts($peer));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function peers(): iterable
    {
        yield 'exact IPv4' => ['203.0.113.10', true];
        yield 'neighbour of exact IPv4' => ['203.0.113.11', false];
        yield 'inside IPv4 network' => ['10.255.1.2', true];
        yield 'outside IPv4 network' => ['11.0.0.1', false];
        yield 'inside IPv6 network' => ['2001:db8:1::5', true];
        yield 'bracketed IPv6' => ['[2001:db8::1]', true];
        yield 'outside IPv6 network' => ['2001:db9::1', false];
        yield 'garbage' => ['not-an-ip', false];
        yield 'empty' => ['', false];
    }

    public function testInvalidEntryIsRejectedAtConstruction(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TrustedProxies(['10.0.0.0/8', 'not-a-network']);
    }

    public function testEnvironmentIsReadWhenNothingIsGiven(): void
    {
        $previous = $_ENV['TRUSTED_PROXY_IPS'] ?? null;
        $_ENV['TRUSTED_PROXY_IPS'] = '192.0.2.0/24, 203.0.113.9';

        try {
            $proxies = new TrustedProxies();

            self::assertTrue($proxies->trusts('192.0.2.77'));
            self::assertTrue($proxies->trusts('203.0.113.9'));
            self::assertFalse($proxies->trusts('198.51.100.1'));
        } finally {
            if ($previous === null) {
                unset($_ENV['TRUSTED_PROXY_IPS']);
            } else {
                $_ENV['TRUSTED_PROXY_IPS'] = $previous;
            }
        }
    }
}
