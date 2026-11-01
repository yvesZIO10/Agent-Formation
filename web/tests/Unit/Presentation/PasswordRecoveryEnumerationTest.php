<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Auth\CreatePasswordRecoveryRequestHandler;
use Presentation\Validation\Validator;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\ValueObjects\Email;
use User\Application\Services\PasswordRecoveryRateLimiter;

final class PasswordRecoveryEnumerationTest extends TestCase
{
    public function testKnownAndUnknownEmailsReceiveTheSameResponse(): void
    {
        $known = $this->handler(false)->handle($this->request('known@example.test'));
        $unknown = $this->handler(true)->handle($this->request('unknown@example.test'));

        self::assertSame(StatusCode::NO_CONTENT->value, $known->getStatusCode());
        self::assertSame($known->getStatusCode(), $unknown->getStatusCode());
        self::assertSame($known->getBody()->getContents(), $unknown->getBody()->getContents());
    }

    public function testRateLimitStopsDispatchAndReturnsRetryAfter(): void
    {
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $limiter = $this->createMock(PasswordRecoveryRateLimiter::class);
        $limiter->expects(self::once())
            ->method('consumeRequest')
            ->with('known@example.test', 'unknown')
            ->willReturn(120);

        $response = (new CreatePasswordRecoveryRequestHandler(
            $validator,
            $dispatcher,
            $limiter
        ))->handle($this->request('known@example.test'));

        self::assertSame(StatusCode::TOO_MANY_REQUESTS->value, $response->getStatusCode());
        self::assertSame('120', $response->getHeaderLine('Retry-After'));
    }

    private function handler(bool $unknown): CreatePasswordRecoveryRequestHandler
    {
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        $dispatcher = $this->createMock(Dispatcher::class);
        $expectation = $dispatcher->expects(self::once())->method('dispatch');
        if ($unknown) {
            $expectation->willThrowException(
                new UserNotFoundException(new Email('unknown@example.test'))
            );
        }

        $limiter = $this->createMock(PasswordRecoveryRateLimiter::class);
        $limiter->expects(self::once())
            ->method('consumeRequest')
            ->willReturn(0);

        return new CreatePasswordRecoveryRequestHandler(
            $validator,
            $dispatcher,
            $limiter
        );
    }

    private function request(string $email): ServerRequest
    {
        return (new ServerRequest())->withParsedBody(['email' => $email]);
    }
}
