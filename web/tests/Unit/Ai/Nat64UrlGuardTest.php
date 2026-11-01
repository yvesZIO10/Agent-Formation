<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\WebResearch\DnsResolverInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use PHPUnit\Framework\TestCase;

/**
 * A DNS64 resolver answers every IPv4-only host with a synthesised AAAA record
 * inside the RFC 6052 well-known prefix, and such resolvers are ordinary on
 * corporate networks. The guard rejected that form outright, so a provider asset
 * served from a plainly public IPv4 could not be downloaded at all — every
 * generated image stayed without its file.
 *
 * The synthesised address is an IPv4 destination wearing an IPv6 hat. Judging
 * the IPv4 it carries keeps the protection exact instead of loosening it.
 */
final class Nat64UrlGuardTest extends TestCase
{
    public function testAPublicIpv4WrappedByDns64IsAllowed(): void
    {
        // 64:ff9b::98e9:3503 carries 152.233.53.3 — the very case that blocked
        // downloads on a DNS64 network.
        $guard = $this->guard(['152.233.53.3', '64:ff9b::98e9:3503']);

        self::assertSame(
            'https://v3b.fal.media/files/image.png',
            $guard->assertPublicHttpUrl('https://v3b.fal.media/files/image.png'),
        );
    }

    public function testTheSynthesisedAddressAloneIsEnough(): void
    {
        // An IPv6-only client sees no A record at all.
        $guard = $this->guard(['64:ff9b::98e9:3503']);

        self::assertSame(
            'https://v3b.fal.media/x.png',
            $guard->assertPublicHttpUrl('https://v3b.fal.media/x.png'),
        );
    }

    /**
     * @dataProvider privateDestinations
     */
    public function testAPrivateIpv4WrappedByDns64IsStillBlocked(string $address, string $carries): void
    {
        $guard = $this->guard([$address]);

        try {
            $guard->assertPublicHttpUrl('https://attacker.test/x.png');
            self::fail("NAT64 carrying {$carries} must stay blocked.");
        } catch (WebResearchRequestException $error) {
            self::assertStringContainsString('non-public', $error->getMessage());
        }
    }

    /** @return array<string,array{string,string}> */
    public static function privateDestinations(): array
    {
        return [
            'loopback' => ['64:ff9b::7f00:1', '127.0.0.1'],
            'rfc1918 10/8' => ['64:ff9b::a00:1', '10.0.0.1'],
            'rfc1918 192.168/16' => ['64:ff9b::c0a8:1', '192.168.0.1'],
            'link-local metadata' => ['64:ff9b::a9fe:a9fe', '169.254.169.254'],
        ];
    }

    public function testTheLocalUseNat64PrefixStaysBlocked(): void
    {
        // 64:ff9b:1::/48 is reserved for local use, so it keeps falling through
        // to the blanket rule rather than being decoded.
        $guard = $this->guard(['64:ff9b:1::98e9:3503']);

        $this->expectException(WebResearchRequestException::class);
        $guard->assertPublicHttpUrl('https://local-nat64.test/x.png');
    }

    public function testOrdinaryGlobalIpv6IsUntouched(): void
    {
        $guard = $this->guard(['2606:4700::6810:85e5']);

        self::assertSame(
            'https://example.test/x.png',
            $guard->assertPublicHttpUrl('https://example.test/x.png'),
        );
    }

    public function testSixToFourIsStillRejected(): void
    {
        // 2002::/16 embeds a destination the client picks, so it is not the same
        // situation as a resolver-synthesised NAT64 address.
        $guard = $this->guard(['2002:c0a8:1::1']);

        $this->expectException(WebResearchRequestException::class);
        $guard->assertPublicHttpUrl('https://sixtofour.test/x.png');
    }

    /** @param list<string> $addresses */
    private function guard(array $addresses): WebResearchUrlGuard
    {
        return new WebResearchUrlGuard(new class ($addresses) implements DnsResolverInterface {
            /** @param list<string> $addresses */
            public function __construct(private array $addresses)
            {
            }

            /** @return list<string> */
            public function resolve(string $host): array
            {
                return $this->addresses;
            }
        });
    }
}
