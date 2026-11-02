<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\Api\Auth\BasicAuthRequestHandler;
use Presentation\Validation\Validator;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use User\Application\Services\AuthenticationRateLimiter;
use User\Application\Services\PasswordVerificationDecoy;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\ValueObjects\Email;

final class BasicAuthRateLimitTest extends TestCase
{
    public function testRateLimitStopsPasswordVerification(): void
    {
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $limiter = $this->createMock(AuthenticationRateLimiter::class);
        $limiter->expects(self::once())
            ->method('consumeLogin')
            ->with('user@example.test', '203.0.113.9')
            ->willReturn(240);

        $response = (new BasicAuthRequestHandler(
            $validator,
            $dispatcher,
            $limiter,
            new PasswordVerificationDecoy(new ArrayAdapter()),
        ))->handle($this->request());

        self::assertSame(
            StatusCode::TOO_MANY_REQUESTS->value,
            $response->getStatusCode(),
        );
        self::assertSame('240', $response->getHeaderLine('Retry-After'));
    }

    public function testUnknownAccountStillReturnsGenericUnauthorized(): void
    {
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->willThrowException(
                new UserNotFoundException(new Email('user@example.test')),
            );
        $limiter = $this->createMock(AuthenticationRateLimiter::class);
        $limiter->expects(self::once())
            ->method('consumeLogin')
            ->willReturn(0);

        $response = (new BasicAuthRequestHandler(
            $validator,
            $dispatcher,
            $limiter,
            new PasswordVerificationDecoy(new ArrayAdapter()),
        ))->handle($this->request());

        self::assertSame(
            StatusCode::UNAUTHORIZED->value,
            $response->getStatusCode(),
        );
        self::assertSame('', $response->getBody()->getContents());
    }

    private function request(): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(ClientIpMiddleware::class, '203.0.113.9')
            ->withParsedBody([
                'email' => 'user@example.test',
                'password' => 'invalid-password',
            ]);
    }
}
