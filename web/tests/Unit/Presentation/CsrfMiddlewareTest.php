<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\Uri;
use PHPUnit\Framework\TestCase;
use Presentation\Jwt\UserJwt;
use Presentation\Middlewares\CsrfMiddleware;
use Presentation\Security\AuthenticationContext;
use Psr\Http\Server\RequestHandlerInterface;
use Tests\Support\Fixtures;

final class CsrfMiddlewareTest extends TestCase
{
    public function testValidCookieRequestPasses(): void
    {
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::once())
            ->method('handle')
            ->willReturn(new EmptyResponse());

        $response = (new CsrfMiddleware())->process(
            $this->cookieRequest('csrf-token'),
            $handler
        );

        self::assertSame(StatusCode::NO_CONTENT->value, $response->getStatusCode());
    }

    /** @dataProvider rejectedRequestProvider */
    public function testInvalidCookieRequestsAreRejected(
        ?string $header,
        string $origin
    ): void {
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::never())->method('handle');
        $request = $this->cookieRequest($header)
            ->withHeader('Origin', $origin);

        $response = (new CsrfMiddleware())->process($request, $handler);

        self::assertSame(StatusCode::FORBIDDEN->value, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
    }

    public static function rejectedRequestProvider(): array
    {
        return [
            'missing header' => [null, 'https://app.avatawork.test'],
            'wrong token' => ['wrong-token', 'https://app.avatawork.test'],
            'cross origin' => ['csrf-token', 'https://attacker.example'],
            'origin with credentials' => [
                'csrf-token',
                'https://user:pass@app.avatawork.test',
            ],
            'origin with path' => [
                'csrf-token',
                'https://app.avatawork.test/attacker',
            ],
            'origin with query' => [
                'csrf-token',
                'https://app.avatawork.test?attacker=1',
            ],
            'origin with fragment' => [
                'csrf-token',
                'https://app.avatawork.test#attacker',
            ],
        ];
    }

    public function testBearerRequestsDoNotRequireBrowserCsrfToken(): void
    {
        [$user] = Fixtures::userAndWorkspace();
        $session = new UserJwt($user, 60);
        $request = (new ServerRequest([], [], new Uri('https://app.avatawork.test/api')))
            ->withMethod('POST')
            ->withAttribute(
                AuthenticationContext::class,
                new AuthenticationContext(AuthenticationContext::BEARER, $session)
            );
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::once())
            ->method('handle')
            ->willReturn(new EmptyResponse());

        $response = (new CsrfMiddleware())->process($request, $handler);

        self::assertSame(StatusCode::NO_CONTENT->value, $response->getStatusCode());
    }

    public function testConfiguredCookiePrefixIsAppliedToCsrfCookie(): void
    {
        $previous = $_ENV['COOKIE_PREFIX'] ?? null;
        $_ENV['COOKIE_PREFIX'] = 'tenant_';

        try {
            $handler = $this->createMock(RequestHandlerInterface::class);
            $handler->expects(self::once())
                ->method('handle')
                ->willReturn(new EmptyResponse());
            $request = $this->cookieRequest('csrf-token')
                ->withCookieParams(['tenant_csrf' => 'csrf-token']);

            $response = (new CsrfMiddleware())->process($request, $handler);

            self::assertSame(
                StatusCode::NO_CONTENT->value,
                $response->getStatusCode()
            );
        } finally {
            if ($previous === null) {
                unset($_ENV['COOKIE_PREFIX']);
            } else {
                $_ENV['COOKIE_PREFIX'] = $previous;
            }
        }
    }

    private function cookieRequest(?string $header): ServerRequest
    {
        [$user] = Fixtures::userAndWorkspace();
        $session = new UserJwt($user, 60, 'csrf-token');
        $request = (new ServerRequest([], [], new Uri('https://app.avatawork.test/api')))
            ->withMethod('POST')
            ->withHeader('Origin', 'https://app.avatawork.test')
            ->withCookieParams(['csrf' => 'csrf-token'])
            ->withAttribute(
                AuthenticationContext::class,
                new AuthenticationContext(AuthenticationContext::COOKIE, $session)
            );

        return $header === null
            ? $request
            : $request->withHeader('X-CSRF-Token', $header);
    }
}
