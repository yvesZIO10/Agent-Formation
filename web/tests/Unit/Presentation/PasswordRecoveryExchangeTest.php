<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use DateTimeImmutable;
use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Cookies\PasswordRecoveryCookie;
use Presentation\Cookies\PasswordRecoveryCookieManager;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\Api\Auth\PasswordResetRequestHandler as ApiHandler;
use Presentation\RequestHandlers\PasswordResetRequestHandler as ViewHandler;
use Presentation\Response\Api\Auth\PasswordResetResponseFactory;
use Presentation\Response\ViewResponse;
use Presentation\Security\PasswordRecoveryExchange;
use Presentation\Security\PasswordResetRequestGuard;
use Presentation\Security\SameOriginPolicy;
use Presentation\Validation\Validator;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Application\Commands\ReadUserCommand;
use User\Application\Commands\ResetPasswordCommand;
use User\Application\Services\PasswordRecoveryRateLimiter;
use User\Application\Services\PasswordResetWorkflow;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\RecoveryToken;

final class PasswordRecoveryExchangeTest extends TestCase
{
    private const USER_ID = '4e745ba9-e6d2-46e9-a6f4-b4585f0b5e89';
    private const TOKEN = 'aJ7vC0xQ91bnM4fRgW5kT8yH2uL6sD3pE9zN1cB7mKo';
    private const FRESH_TOKEN = 'Zq3xW8vB1nM6kR4tY7uI0oP2aS5dF9gH3jK1lE8cV4b';

    private ?string $previousEnvironment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnvironment = $_ENV['ENVIRONMENT'] ?? null;
        $_ENV['ENVIRONMENT'] = 'prod';
    }

    protected function tearDown(): void
    {
        if ($this->previousEnvironment === null) {
            unset($_ENV['ENVIRONMENT']);
        } else {
            $_ENV['ENVIRONMENT'] = $this->previousEnvironment;
        }
        parent::tearDown();
    }

    public function testLegacyLinkIsExchangedForScopedHttpOnlyCookie(): void
    {
        $user = $this->createMock(UserEntity::class);
        // The link's token is spent: only a fresh one reaches the cookie.
        $user->expects(self::once())
            ->method('exchangeRecoveryToken')
            ->with(self::callback(
                static fn(RecoveryToken $token): bool => $token->value === self::TOKEN
            ))
            ->willReturn(new RecoveryToken(self::FRESH_TOKEN));
        $user->expects(self::once())
            ->method('validateRecoveryToken')
            ->with(self::callback(
                static fn(RecoveryToken $token): bool => $token->value === self::FRESH_TOKEN
            ))
            ->willReturn(true);
        $user->method('getRecoveryTokenExpiresAt')
            ->willReturn(new DateTimeImmutable('+30 minutes'));

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::exactly(2))
            ->method('dispatch')
            ->with(self::isInstanceOf(ReadUserCommand::class))
            ->willReturn($user);

        $request = (new ServerRequest(
            uri: 'https://app.avatawork.test/recovery/'
                . self::USER_ID . '/' . self::TOKEN,
        ))
            ->withAttribute('id', self::USER_ID)
            ->withAttribute('token', self::TOKEN);
        $response = $this->viewHandler($dispatcher)->handle($request);

        self::assertSame(StatusCode::SEE_OTHER->value, $response->getStatusCode());
        self::assertSame('/recovery/' . self::USER_ID, $response->getHeaderLine('Location'));
        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
        self::assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
        $cookie = $response->getHeaderLine('Set-Cookie');
        self::assertStringContainsString('HttpOnly', $cookie);
        self::assertStringContainsString('Secure', $cookie);
        self::assertStringContainsString('SameSite=strict', $cookie);
        self::assertStringContainsString(
            'Path=' . PasswordRecoveryCookie::pathForUser(self::USER_ID),
            $cookie,
        );
        self::assertStringNotContainsString(self::TOKEN, $response->getHeaderLine('Location'));
        self::assertStringContainsString(self::FRESH_TOKEN, $cookie);
        self::assertStringNotContainsString(self::TOKEN, $cookie);
    }

    public function testCleanPageContainsNoRecoveryTokenOrThirdPartyLayout(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $request = (new ServerRequest(
            uri: 'https://app.avatawork.test/recovery/' . self::USER_ID,
        ))->withAttribute('id', self::USER_ID);

        $response = $this->viewHandler($dispatcher)->handle($request);

        self::assertInstanceOf(ViewResponse::class, $response);
        self::assertSame('/templates/product.twig', $response->getTemplate());
        self::assertStringNotContainsString(
            self::TOKEN,
            json_encode($response->getData(), JSON_THROW_ON_ERROR),
        );
        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
        self::assertStringContainsString(
            "default-src 'none'",
            $response->getHeaderLine('Content-Security-Policy'),
        );

        $template = file_get_contents('resources/views/templates/product.twig');
        self::assertIsString($template);
        foreach (['googletagmanager', 'intercom', 'onesignal'] as $needle) {
            self::assertStringNotContainsString($needle, strtolower($template));
        }
        // The audience tools are drawn only for the public marketing pages (page.url), which this page is not.
        self::assertArrayNotHasKey('url', (array) ($response->getData()['page'] ?? []));
        self::assertMatchesRegularExpression(
            "~\{% if page\.url is defined %\}\s*\{% set tracking = include\('/snippets/script-tags/head\.twig'\)~",
            $template,
        );
    }

    public function testSameOriginPostUsesCookieAndClearsItAfterReset(): void
    {
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $limiter = $this->createMock(PasswordRecoveryRateLimiter::class);
        $limiter->expects(self::once())
            ->method('consumeReset')
            ->with(self::USER_ID, '203.0.113.8')
            ->willReturn(0);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(function (object $command): bool {
                self::assertInstanceOf(ResetPasswordCommand::class, $command);
                self::assertSame(self::TOKEN, $command->token->value);
                self::assertSame('new-secure-password', $command->newPassword->value);
                return true;
            }));

        $response = $this->apiHandler(
            $validator,
            $dispatcher,
            $limiter,
        )->handle($this->resetRequest('https://app.avatawork.test'));

        self::assertSame(StatusCode::NO_CONTENT->value, $response->getStatusCode());
        self::assertStringContainsString('Max-Age=0', $response->getHeaderLine('Set-Cookie'));
        self::assertStringNotContainsString(self::TOKEN, $response->getHeaderLine('Set-Cookie'));
        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
    }

    public function testCrossOriginPostIsRejectedBeforeValidationOrDispatch(): void
    {
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::never())->method('validateRequest');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $limiter = $this->createMock(PasswordRecoveryRateLimiter::class);
        $limiter->expects(self::never())->method('consumeReset');

        $response = $this->apiHandler(
            $validator,
            $dispatcher,
            $limiter,
        )->handle($this->resetRequest('https://attacker.example'));

        self::assertSame(StatusCode::FORBIDDEN->value, $response->getStatusCode());
        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
    }

    private function resetRequest(string $origin): ServerRequest
    {
        return (new ServerRequest(
            uri: 'https://app.avatawork.test/api/auth/recovery/' . self::USER_ID,
            method: 'POST',
        ))
            ->withHeader('Origin', $origin)
            ->withAttribute('id', self::USER_ID)
            ->withAttribute(ClientIpMiddleware::class, '203.0.113.8')
            ->withCookieParams([
                PasswordRecoveryCookie::nameForUser(self::USER_ID) => self::TOKEN,
            ])
            ->withParsedBody(['password' => 'new-secure-password']);
    }

    private function viewHandler(Dispatcher $dispatcher): ViewHandler
    {
        return new ViewHandler(new PasswordRecoveryExchange(
            $dispatcher,
            new PasswordRecoveryCookieManager(true),
        ), $dispatcher);
    }

    private function apiHandler(
        Validator $validator,
        Dispatcher $dispatcher,
        PasswordRecoveryRateLimiter $limiter,
    ): ApiHandler {
        $cookies = new PasswordRecoveryCookieManager(true);

        return new ApiHandler(
            new PasswordResetRequestGuard(
                $validator,
                $cookies,
                new SameOriginPolicy(),
            ),
            new PasswordResetWorkflow($dispatcher, $limiter),
            new PasswordResetResponseFactory($cookies),
        );
    }
}
