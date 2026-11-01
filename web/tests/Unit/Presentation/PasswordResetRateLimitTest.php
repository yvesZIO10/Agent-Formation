<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Cookies\PasswordRecoveryCookie;
use Presentation\Cookies\PasswordRecoveryCookieManager;
use Presentation\RequestHandlers\Api\Auth\PasswordResetRequestHandler;
use Presentation\Response\Api\Auth\PasswordResetResponseFactory;
use Presentation\Security\PasswordResetRequestGuard;
use Presentation\Security\SameOriginPolicy;
use Presentation\Validation\Validator;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Application\Services\PasswordRecoveryRateLimiter;
use User\Application\Services\PasswordResetWorkflow;

final class PasswordResetRateLimitTest extends TestCase
{
    public function testBruteForceLimitStopsPasswordResetDispatch(): void
    {
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $limiter = $this->createMock(PasswordRecoveryRateLimiter::class);
        $limiter->expects(self::once())
            ->method('consumeReset')
            ->with('user-id', 'unknown')
            ->willReturn(300);

        $token = str_repeat('x', 43);
        $request = (new ServerRequest(
            uri: 'https://app.avatawork.test/api/auth/recovery/user-id',
            method: 'POST',
        ))
            ->withHeader('Origin', 'https://app.avatawork.test')
            ->withAttribute('id', 'user-id')
            ->withCookieParams([
                PasswordRecoveryCookie::nameForUser('user-id') => $token,
            ])
            ->withParsedBody(['password' => 'new-secure-password']);
        $cookies = new PasswordRecoveryCookieManager(true);
        $response = (new PasswordResetRequestHandler(
            new PasswordResetRequestGuard(
                $validator,
                $cookies,
                new SameOriginPolicy(),
            ),
            new PasswordResetWorkflow($dispatcher, $limiter),
            new PasswordResetResponseFactory($cookies),
        ))->handle($request);

        self::assertSame(StatusCode::TOO_MANY_REQUESTS->value, $response->getStatusCode());
        self::assertSame('300', $response->getHeaderLine('Retry-After'));
    }
}
