<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Ai\Infrastructure\Services\WebResearch\DnsResolverInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Laminas\Diactoros\Uri;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Http\AddressGuard;
use Shared\Infrastructure\Http\Exceptions\BlockedAddressException;

/** k10: one rule set for every address a user supplies. */
final class AddressGuardTest extends TestCase
{
    private const PRIVATE = [
        '10.0.0.1', '127.0.0.1', '169.254.169.254', '192.168.1.1', '172.16.0.1', '100.64.0.1',
        '192.175.48.1', '192.31.196.1', '::1', 'fc00::1', 'fe80::1', '::ffff:10.0.0.1',
        '64:ff9b::a00:1', '64:ff9b:1::98e9:3503', '2001:10::1', '2001:db8::1', '2002::1', '4000::1',
    ];

    private const PUBLIC = ['8.8.8.8', '2606:4700::1111', '::ffff:8.8.8.8', '64:ff9b::98e9:3503'];

    private array $env = [];

    protected function setUp(): void
    {
        $this->env = $_ENV;
    }

    protected function tearDown(): void
    {
        $_ENV = $this->env;
    }

    public function testBothGuardsRefuseAndAllowTheSameAddresses(): void
    {
        $web = new WebResearchUrlGuard(new class implements DnsResolverInterface {
            public function resolve(string $host): array { return []; }
        });

        foreach (self::PRIVATE as $ip) {
            self::assertFalse(AddressGuard::isPublicAddress($ip), $ip);
            try {
                $web->validate('https://[' . $ip . ']/');
                self::fail('web reading accepted ' . $ip);
            } catch (WebResearchRequestException) {
            }
        }
        foreach (self::PUBLIC as $ip) {
            self::assertTrue(AddressGuard::isPublicAddress($ip), $ip);
        }
    }

    public function testReservedNamesAndNumericFormsAreRefused(): void
    {
        foreach (['localhost', 'localhost.', 'printer.local', 'nas.home', 'db.internal', '2130706433', '0x7f.1'] as $host) {
            self::assertTrue(AddressGuard::isReservedHost($host), $host);
        }
        foreach (['example.com', '8.8.8.8', '2606:4700::1111'] as $host) {
            self::assertFalse(AddressGuard::isReservedHost($host), $host);
        }
    }

    public function testAPrivateAddressOpensOnlyOnADeveloperMachineThatSaysSo(): void
    {
        $uri = new Uri('http://127.0.0.1:3000/mcp');

        $_ENV['MCP_CONNECTIONS_ALLOW_PRIVATE'] = '1';
        $_ENV['ENVIRONMENT'] = 'prod';
        try {
            (new AddressGuard())->check($uri);
            self::fail('a private address opened outside dev');
        } catch (BlockedAddressException) {
        }

        $_ENV['ENVIRONMENT'] = 'dev';
        self::assertSame('127.0.0.1', (new AddressGuard())->check($uri)->ip);
    }
}
