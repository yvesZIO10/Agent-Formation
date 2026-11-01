<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use DateTimeImmutable;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use PHPUnit\Framework\TestCase;
use Presentation\Cookies\PreviewCookie;
use Presentation\Cookies\UserCookie;
use Presentation\Jwt\UserJwt;
use Presentation\Middlewares\UserMiddleware;
use ReflectionMethod;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;
use UnexpectedValueException;
use Laminas\Diactoros\ServerRequest;
use Easy\Container\Container;
use Presentation\Response\Api\Auth\AuthResponse;

final class Security41Test extends TestCase
{
    public function testUserCookieIsHttpOnlyAndSameSiteLax(): void
    {
        $cookie = new UserCookie('token', new DateTimeImmutable('+1 hour'));
        $header = $cookie->toHeaderValue();

        self::assertTrue($cookie->isHttpOnly());
        self::assertSame('lax', $cookie->getSameSite());
        self::assertStringContainsString('HttpOnly', $header);
        self::assertStringContainsString('SameSite=lax', $header);
    }

    public function testPreviewCookieCannotBeReadByScriptsOrSentInsecurely(): void
    {
        $cookie = new PreviewCookie('avatawork/default');
        $header = $cookie->toHeaderValue();

        self::assertTrue($cookie->isSecure());
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame('lax', $cookie->getSameSite());
        self::assertStringContainsString('Secure', $header);
        self::assertStringContainsString('HttpOnly', $header);
        self::assertStringContainsString('SameSite=lax', $header);
    }

    public function testEveryGeneratedUserJwtHasAnExpiration(): void
    {
        $previousKey = $_ENV['JWT_TOKEN'] ?? null;
        $_ENV['JWT_TOKEN'] = str_repeat('a', 32);
        [$user] = Fixtures::userAndWorkspace();
        try {
            $token = (new UserJwt($user, 60))->getJwtString();
            $payload = JWT::decode($token, new Key((string) $_ENV['JWT_TOKEN'], 'HS256'));
        } finally {
            if ($previousKey === null) {
                unset($_ENV['JWT_TOKEN']);
            } else {
                $_ENV['JWT_TOKEN'] = $previousKey;
            }
        }

        self::assertTrue(property_exists($payload, 'exp'));
        self::assertGreaterThan(time(), $payload->exp);
        self::assertLessThanOrEqual(time() + 60, $payload->exp);
        self::assertSame($user->getSessionVersion(), $payload->sv);
        foreach (['email', 'first_name', 'last_name', 'avatar', 'is_admin'] as $claim) {
            self::assertFalse(property_exists($payload, $claim));
        }
    }

    public function testAuthenticationResponseNeverExposesJwtToJavascript(): void
    {
        $previousKey = $_ENV['JWT_TOKEN'] ?? null;
        $_ENV['JWT_TOKEN'] = str_repeat('e', 32);
        [$user] = Fixtures::userAndWorkspace();

        try {
            $response = new AuthResponse($user);
            $payload = json_decode((string) $response->getBody(), true);
        } finally {
            if ($previousKey === null) {
                unset($_ENV['JWT_TOKEN']);
            } else {
                $_ENV['JWT_TOKEN'] = $previousKey;
            }
        }

        self::assertArrayNotHasKey('jwt', $payload);
        self::assertTrue($payload['authenticated']);
        self::assertCount(2, $response->getHeader('Set-Cookie'));
        self::assertStringContainsString('HttpOnly', $response->getHeader('Set-Cookie')[0]);
        self::assertStringNotContainsString('HttpOnly', $response->getHeader('Set-Cookie')[1]);
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
    }

    public function testSessionVersionRevokesPreviouslyIssuedJwt(): void
    {
        $previousKey = $_ENV['JWT_TOKEN'] ?? null;
        $_ENV['JWT_TOKEN'] = str_repeat('f', 32);
        [$user] = Fixtures::userAndWorkspace();
        $token = (new UserJwt($user, 60))->getJwtString();

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->willReturn($user);
        $container = new Container();
        $container->set(Dispatcher::class, $dispatcher);
        new \Application($container);
        $user->revokeSessions();

        try {
            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessage('session has been revoked');
            UserJwt::createFromJwtString($token);
        } finally {
            if ($previousKey === null) {
                unset($_ENV['JWT_TOKEN']);
            } else {
                $_ENV['JWT_TOKEN'] = $previousKey;
            }
        }
    }

    public function testJwtWithoutExpirationIsRejectedBeforeUserLookup(): void
    {
        $previousKey = $_ENV['JWT_TOKEN'] ?? null;
        $_ENV['JWT_TOKEN'] = str_repeat('b', 32);
        $token = JWT::encode(['sub' => 'legacy-user'], (string) $_ENV['JWT_TOKEN'], 'HS256');

        try {
            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessage('expiration claim is required');
            UserJwt::createFromJwtString($token);
        } finally {
            if ($previousKey === null) {
                unset($_ENV['JWT_TOKEN']);
            } else {
                $_ENV['JWT_TOKEN'] = $previousKey;
            }
        }
    }

    public function testExpiredJwtIsRejected(): void
    {
        $previousKey = $_ENV['JWT_TOKEN'] ?? null;
        $_ENV['JWT_TOKEN'] = str_repeat('c', 32);
        $token = JWT::encode([
            'sub' => 'expired-user',
            'exp' => time() - 60,
        ], (string) $_ENV['JWT_TOKEN'], 'HS256');

        try {
            $this->expectException(\Firebase\JWT\ExpiredException::class);
            UserJwt::createFromJwtString($token);
        } finally {
            if ($previousKey === null) {
                unset($_ENV['JWT_TOKEN']);
            } else {
                $_ENV['JWT_TOKEN'] = $previousKey;
            }
        }
    }

    public function testMiddlewareTreatsJwtWithoutExpirationAsAnonymous(): void
    {
        $previousKey = $_ENV['JWT_TOKEN'] ?? null;
        $_ENV['JWT_TOKEN'] = str_repeat('d', 32);
        $token = JWT::encode(['sub' => 'legacy-user'], (string) $_ENV['JWT_TOKEN'], 'HS256');
        $request = (new ServerRequest())
            ->withHeader('Authorization', 'Bearer ' . $token);
        $middleware = new UserMiddleware($this->createStub(Dispatcher::class));
        $method = new ReflectionMethod(UserMiddleware::class, 'getUser');

        try {
            self::assertNull($method->invoke($middleware, $request));
        } finally {
            if ($previousKey === null) {
                unset($_ENV['JWT_TOKEN']);
            } else {
                $_ENV['JWT_TOKEN'] = $previousKey;
            }
        }
    }

    /** @dataProvider malformedBearerHeaders */
    public function testBearerHeaderMustMatchTheEntireHeader(string $header): void
    {
        $middleware = new UserMiddleware($this->createStub(Dispatcher::class));
        $method = new ReflectionMethod(
            UserMiddleware::class,
            'getTokenFromAuthorizationHeader',
        );
        $request = (new ServerRequest())->withHeader('Authorization', $header);

        self::assertNull($method->invoke($middleware, $request));
    }

    public static function malformedBearerHeaders(): iterable
    {
        yield 'embedded scheme' => ['Basic abc Bearer token'];
        yield 'trailing data' => ['Bearer token unexpected'];
        yield 'missing token' => ['Bearer'];
        yield 'oversized token' => ['Bearer ' . str_repeat('a', 4097)];
    }

    public function testBearerSchemeIsCaseInsensitiveAndStrict(): void
    {
        $middleware = new UserMiddleware($this->createStub(Dispatcher::class));
        $method = new ReflectionMethod(
            UserMiddleware::class,
            'getTokenFromAuthorizationHeader',
        );
        $request = (new ServerRequest())->withHeader(
            'Authorization',
            'bearer header.payload.signature',
        );

        self::assertSame(
            'header.payload.signature',
            $method->invoke($middleware, $request),
        );
    }
}
