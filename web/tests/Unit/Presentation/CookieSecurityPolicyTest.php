<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Presentation\Cookies\CookieSecurityPolicy;
use Presentation\Cookies\CsrfCookie;
use Presentation\Cookies\OAuthTransactionCookie;
use Presentation\Cookies\UserCookie;

final class CookieSecurityPolicyTest extends TestCase
{
    /** @var array<string, string|null> */
    private array $previous = [];

    protected function setUp(): void
    {
        foreach (['ENVIRONMENT', 'COOKIE_SECURE'] as $name) {
            $this->previous[$name] = $_ENV[$name] ?? null;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $name => $value) {
            if ($value === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $value;
            }
        }
    }

    public function testProductionIsAlwaysSecure(): void
    {
        $_ENV['ENVIRONMENT'] = 'prod';
        $_ENV['COOKIE_SECURE'] = 'false';

        self::assertTrue((new CookieSecurityPolicy())->isSecure());
    }

    public function testProductionEnvironmentNameIsNormalized(): void
    {
        $_ENV['ENVIRONMENT'] = ' Prod ';
        $_ENV['COOKIE_SECURE'] = 'false';

        self::assertTrue((new CookieSecurityPolicy())->isSecure());
    }

    /**
     * @dataProvider overrideValues
     */
    public function testOverrideDecidesOutsideProduction(
        string $value,
        bool $expected,
    ): void {
        $_ENV['ENVIRONMENT'] = 'dev';
        $_ENV['COOKIE_SECURE'] = $value;

        self::assertSame($expected, (new CookieSecurityPolicy())->isSecure());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function overrideValues(): iterable
    {
        yield 'true' => ['true', true];
        yield 'one' => ['1', true];
        yield 'yes' => ['yes', true];
        yield 'false' => ['false', false];
        yield 'zero' => ['0', false];
        yield 'garbage is not secure' => ['whatever', false];
    }

    public function testEmptyOverrideFallsBackToSiteOption(): void
    {
        $_ENV['ENVIRONMENT'] = 'dev';
        $_ENV['COOKIE_SECURE'] = '';

        // The test container has no "site is secure" option: not secure.
        self::assertFalse((new CookieSecurityPolicy())->isSecure());
    }

    public function testEveryBrowserCookieFollowsThePolicyInProduction(): void
    {
        $_ENV['ENVIRONMENT'] = 'prod';
        $expires = new DateTimeImmutable('+1 hour');

        $cookies = [
            new UserCookie('token', $expires),
            new CsrfCookie(str_repeat('c', 43), $expires),
            new OAuthTransactionCookie(
                str_repeat('a', 43),
                str_repeat('b', 43),
                $expires,
                'google',
            ),
        ];

        foreach ($cookies as $cookie) {
            self::assertTrue($cookie->isSecure(), $cookie->getName());
            self::assertStringContainsString('Secure', $cookie->toHeaderValue());
        }
    }

    public function testBrowserCookiesCanBeInsecureForLocalHttpTesting(): void
    {
        $_ENV['ENVIRONMENT'] = 'dev';
        $_ENV['COOKIE_SECURE'] = 'false';
        $expires = new DateTimeImmutable('+1 hour');

        self::assertFalse((new UserCookie('token', $expires))->isSecure());
        self::assertFalse((new CsrfCookie('csrf', $expires))->isSecure());
    }
}
