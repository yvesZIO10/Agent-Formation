<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Middlewares\CaptchaMiddleware;
use Presentation\RequestHandlers\Api\Auth\BasicAuthRequestHandler;
use Presentation\RequestHandlers\Api\Auth\CreatePasswordRecoveryRequestHandler;
use Presentation\RequestHandlers\Api\Auth\SignupRequestHandler;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionClass;
use User\Infrastructure\Services\Captcha\GoogleRecaptcha;
use User\Infrastructure\Services\Captcha\VerificationFailedException;

/**
 * US-104: when the captcha is enabled, no authentication request reaches its
 * handler without a token the provider accepted.
 */
final class CaptchaMiddlewareTest extends TestCase
{
    private int $handled = 0;

    public function testDisabledCaptchaAsksNothing(): void
    {
        $captcha = $this->createMock(GoogleRecaptcha::class);
        $captcha->expects(self::never())->method('verifyToken');

        (new CaptchaMiddleware($captcha, false))->process($this->request([]), $this->handler());

        self::assertSame(1, $this->handled);
    }

    public function testCaptchaIsDisabledUnlessTheOptionSaysOtherwise(): void
    {
        $captcha = $this->createMock(GoogleRecaptcha::class);
        $captcha->expects(self::never())->method('verifyToken');

        (new CaptchaMiddleware($captcha))->process($this->request([]), $this->handler());

        self::assertSame(1, $this->handled);
    }

    public function testAcceptedTokenLetsTheRequestThrough(): void
    {
        $captcha = $this->createMock(GoogleRecaptcha::class);
        $captcha->expects(self::once())->method('verifyToken')->with('token-of-the-browser');

        (new CaptchaMiddleware($captcha, true))->process(
            $this->request(['captcha-token' => 'token-of-the-browser']),
            $this->handler(),
        );

        self::assertSame(1, $this->handled);
    }

    /**
     * @dataProvider unusableTokens
     * @param array<string, mixed> $body
     */
    public function testRequestWithoutUsableTokenNeverReachesTheHandler(array $body): void
    {
        $captcha = $this->createMock(GoogleRecaptcha::class);
        $captcha->expects(self::never())->method('verifyToken');

        try {
            (new CaptchaMiddleware($captcha, true))->process($this->request($body), $this->handler());
            self::fail('The request went through without a captcha token.');
        } catch (ValidationException $exception) {
            self::assertSame('captcha-token', $exception->getParam());
        }

        self::assertSame(0, $this->handled);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unusableTokens(): iterable
    {
        yield 'no token' => [[]];
        yield 'empty token' => [['captcha-token' => '']];
        yield 'token as a list' => [['captcha-token' => ['a', 'b']]];
        yield 'token as a number' => [['captcha-token' => 12345]];
    }

    public function testRefusedTokenNeverReachesTheHandler(): void
    {
        $captcha = $this->createMock(GoogleRecaptcha::class);
        $captcha->method('verifyToken')->willThrowException(new VerificationFailedException());

        try {
            (new CaptchaMiddleware($captcha, true))->process(
                $this->request(['captcha-token' => 'forged']),
                $this->handler(),
            );
            self::fail('A refused captcha token went through.');
        } catch (ValidationException $exception) {
            self::assertSame('Captcha verification failed', $exception->getMessage());
        }

        self::assertSame(0, $this->handled);
    }

    /**
     * @dataProvider protectedHandlers
     * @param class-string $handler
     */
    public function testAuthenticationEndpointsAreBehindTheCaptcha(string $handler): void
    {
        $middlewares = [];
        foreach ((new ReflectionClass($handler))->getAttributes() as $attribute) {
            $middlewares = [...$middlewares, ...array_values($attribute->getArguments())];
        }

        self::assertContains(CaptchaMiddleware::class, $middlewares, $handler);
    }

    /** @return iterable<string, array{class-string}> */
    public static function protectedHandlers(): iterable
    {
        yield 'login' => [BasicAuthRequestHandler::class];
        yield 'signup' => [SignupRequestHandler::class];
        yield 'password recovery' => [CreatePasswordRecoveryRequestHandler::class];
    }

    /** @param array<string, mixed> $body */
    private function request(array $body): ServerRequestInterface
    {
        return (new ServerRequest())->withParsedBody((object) $body);
    }

    private function handler(): RequestHandlerInterface
    {
        return new class (function (): void {
            $this->handled++;
        }) implements RequestHandlerInterface {
            public function __construct(private \Closure $reached)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ($this->reached)();

                return new EmptyResponse();
            }
        };
    }
}
