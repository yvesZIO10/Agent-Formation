<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use DateTimeImmutable;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Jwt\UserJwt;
use Presentation\Middlewares\UserMiddleware;
use Tests\Support\Fixtures;

/** t28: Yves was sent back to the login page every 2 h in the middle of the recette (04/10). */
final class SessionRenewalTest extends TestCase
{
    private string|false $secret;

    protected function setUp(): void
    {
        $this->secret = getenv('JWT_TOKEN');
        putenv('JWT_TOKEN=test-only-jwt-secret-of-sufficient-length-0123456789');
        $_ENV['JWT_TOKEN'] = 'test-only-jwt-secret-of-sufficient-length-0123456789';
    }

    protected function tearDown(): void
    {
        putenv($this->secret === false ? 'JWT_TOKEN' : 'JWT_TOKEN=' . $this->secret);
        unset($_ENV['JWT_TOKEN']);
    }

    public function testAShortSessionIsRenewedPastHalfItsLifeAndNeverBeyondTwelveHours(): void
    {
        [$user] = Fixtures::userAndWorkspace();
        $login = 1_000_000;
        $session = fn (int $end) => new UserJwt($user, new DateTimeImmutable('@' . $end), csrfHash: 'h', issuedAt: $login);

        self::assertNull($session($login + 7200)->renewed($login + 600), 'still fresh: nothing to do');
        $renewed = $session($login + 7200)->renewed($login + 5000);
        self::assertSame($login + 5000 + 7200, $renewed->getExpiresAt()->getTimestamp());
        self::assertFalse($renewed->wasIssuedWithin(60), 'the login time is kept for recent-login checks');
        $late = $session($login + 42000)->renewed($login + 40000);
        self::assertSame($login + UserJwt::SHORT_SESSION_MAX, $late->getExpiresAt()->getTimestamp(), 'capped at 12 h after login');
        self::assertNull($session($login + UserJwt::SHORT_SESSION_MAX)->renewed($login + 42500), 'at the cap: log in again');
        self::assertNull(
            (new UserJwt($user, new DateTimeImmutable('@' . ($login + UserJwt::TTL_LONG)), issuedAt: $login))->renewed($login + UserJwt::TTL_LONG - 100),
            'a « remember me » session keeps its own 7 days',
        );
    }

    public function testOnlyWhatThePersonDoesRenewsTheCookies(): void
    {
        [$user] = Fixtures::userAndWorkspace();
        $session = new UserJwt($user, new DateTimeImmutable('+10 minutes'), csrfHash: hash('sha256', 'csrf'), issuedAt: time() - 6000);
        $renew = new \ReflectionMethod(UserMiddleware::class, 'renewSession');
        $request = fn (string $method, string $accept) => (new ServerRequest([], [], '/app/chat', $method))
            ->withHeader('Accept', $accept)->withCookieParams(['csrf' => 'csrf', 'user' => 'old']);

        $post = $renew->invoke(null, $request('POST', 'application/json'), new Response(), $session);
        $cookies = implode("\n", $post->getHeader('Set-Cookie'));
        self::assertStringContainsString('user=', $cookies);
        self::assertStringContainsString('csrf=csrf', $cookies);

        self::assertSame([], $renew->invoke(null, $request('GET', 'application/json'), new Response(), $session)->getHeader('Set-Cookie'), 'a poll renews nothing');
        self::assertNotSame([], $renew->invoke(null, $request('GET', 'text/html,application/xhtml+xml'), new Response(), $session)->getHeader('Set-Cookie'), 'opening a page does');
        self::assertSame([], $renew->invoke(null, $request('POST', 'application/json'), new Response(status: 403), $session)->getHeader('Set-Cookie'), 'a refused request does not');
    }
}
