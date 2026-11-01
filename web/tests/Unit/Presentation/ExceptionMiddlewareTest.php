<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Domain\Exceptions\InsufficientCreditsException;
use Billing\Domain\Exceptions\UsageLimitException;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\UriFactory;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Presentation\Middlewares\ExceptionMiddleware;
use Easy\Http\Message\StatusCode;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

final class ExceptionMiddlewareTest extends TestCase
{
    /** @dataProvider graphStatuses */
    public function testGraphFailureRemainsJson(?int $status, int $expected): void
    {
        $handler = new class($status) implements RequestHandlerInterface {
            public function __construct(private ?int $status) {}
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new \Microsoft\Application\Graph\GraphClientException('GRAPH_REQUEST_FAILED', 'Microsoft request failed.', $this->status);
            }
        };
        $middleware = new ExceptionMiddleware(new UriFactory(), $this->createStub(LoggerInterface::class), false);
        $response = $middleware->process(new ServerRequest(uri: '/api/sharepoint', method: 'GET'), $handler);
        $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($expected, $response->getStatusCode());
        self::assertSame('GRAPH_REQUEST_FAILED', $payload['code']);
        self::assertNotEmpty($payload['correlation_id']);
    }

    public function graphStatuses(): array
    {
        return [[400, 400], [403, 403], [429, 429], [503, 503], [null, 502], [999, 502]];
    }

    public function testCreditAndUsageErrorsHaveStableMessagesAndCodes(): void
    {
        $cases = [
            [
                new InsufficientCreditsException('provider-secret-must-not-leak'),
                'insufficient_credits',
                'Not enough credits for this operation.',
            ],
            [
                new UsageLimitException('billing-secret-must-not-leak'),
                'usage_limit_reached',
                'The usage limit for this period has been reached.',
            ],
        ];
        $middleware = new ExceptionMiddleware(
            new UriFactory(),
            $this->createStub(LoggerInterface::class),
            false,
        );

        foreach ($cases as [$error, $code, $message]) {
            $handler = new class($error) implements RequestHandlerInterface {
                public function __construct(private \Throwable $error)
                {
                }

                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    throw $this->error;
                }
            };
            $response = $middleware->process(
                new ServerRequest(uri: '/api/credits', method: 'POST'),
                $handler,
            );
            $payload = json_decode(
                (string) $response->getBody(),
                true,
                flags: JSON_THROW_ON_ERROR,
            );

            self::assertSame(403, $response->getStatusCode());
            self::assertSame($code, $payload['code']);
            self::assertSame($message, $payload['message']);
            self::assertStringNotContainsString('secret', (string) $response->getBody());
        }
    }

    public function testStableHttpErrorCodeIsSerializedForApiClients(): void
    {
        $logger = $this->createStub(LoggerInterface::class);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new HttpException(
                    'Generation already active.',
                    StatusCode::CONFLICT,
                    errorCode: 'generation_in_progress',
                    details: [
                        'required' => 12,
                        'remaining' => 3,
                    ],
                );
            }
        };

        $middleware = new ExceptionMiddleware(new UriFactory(), $logger, false);
        $response = $middleware->process(
            new ServerRequest(uri: '/api/ai/conversations/id/messages', method: 'POST'),
            $handler
        );
        $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('generation_in_progress', $payload['code']);
        self::assertSame('Generation already active.', $payload['message']);
        self::assertSame(12, $payload['required']);
        self::assertSame(3, $payload['remaining']);
    }

    public function testUnexpectedExceptionIsLoggedWithoutChangingHtmlResponseContract(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with(
                'Unhandled request exception',
                self::callback(static function (array $context): bool {
                    return $context['exception'] instanceof RuntimeException
                        && $context['type'] === RuntimeException::class
                        && $context['method'] === 'GET'
                        && $context['path'] === '/app/coach';
                })
            );

        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new RuntimeException('Expected test exception');
            }
        };

        $middleware = new ExceptionMiddleware(new UriFactory(), $logger, false);
        $response = $middleware->process(
            new ServerRequest(uri: '/app/coach', method: 'GET'),
            $handler
        );

        self::assertSame(500, $response->getStatusCode());
        // Exigence 10 : une page qui explique, sans un mot de l'exception.
        self::assertStringContainsString('Something went wrong', (string) $response->getBody());
        self::assertStringContainsString($response->getHeaderLine('X-Correlation-Id'), (string) $response->getBody());
        self::assertStringNotContainsString('secret', (string) $response->getBody());
    }

    public function testUnexpectedApiExceptionIsAlwaysGenericAndCorrelated(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with(
                'Unhandled request exception',
                self::callback(static function (array $context): bool {
                    return $context['exception'] instanceof RuntimeException
                        && $context['correlation_id'] === 'release-check-42'
                        && $context['debug_enabled'] === true;
                })
            );

        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new RuntimeException('provider-secret-must-not-leak');
            }
        };

        $request = (new ServerRequest(
            uri: '/api/watch-runs/unknown',
            method: 'GET'
        ))->withHeader('X-Request-Id', 'release-check-42');
        $middleware = new ExceptionMiddleware(new UriFactory(), $logger, true);
        $response = $middleware->process($request, $handler);
        $payload = json_decode(
            (string) $response->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR
        );

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('unexpected_error', $payload['code']);
        self::assertSame('release-check-42', $payload['correlation_id']);
        self::assertSame(
            'release-check-42',
            $response->getHeaderLine('X-Correlation-Id')
        );
        self::assertStringNotContainsString(
            'provider-secret',
            (string) $response->getBody()
        );
    }
    /** Exigence 10 : le message dit combien il en faut, combien il reste. */
    public function testInsufficientCreditsMessageCarriesTheNumbers(): void
    {
        $middleware = new ExceptionMiddleware(new UriFactory(), $this->createStub(LoggerInterface::class), false);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw \Ai\Domain\Exceptions\InsufficientCreditsException::forShortfall(12.5, 3.0);
            }
        };

        $response = $middleware->process(new ServerRequest(uri: '/api/credits', method: 'POST'), $handler);
        $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('This generation needs 12,5 credits; you have 3 left. Top up from Billing to continue.', $payload['message']);
        self::assertEqualsWithDelta(12.5, $payload['required'], 0.0);
        self::assertEqualsWithDelta(3.0, $payload['available'], 0.0);
    }
}
