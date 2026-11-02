<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use DateTimeImmutable;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\Uri;
use PHPUnit\Framework\TestCase;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;
use User\Infrastructure\SSO\IdentityProviderInterface;
use User\Infrastructure\SSO\OAuthTransaction;
use User\Infrastructure\SSO\OAuthTransactionStore;
use Presentation\RequestHandlers\OAuthStartRequestHandler;

final class OAuthStartRequestHandlerTest extends TestCase
{
    public function testTransactionCookieIsAlwaysSecureInProduction(): void
    {
        $previous = $_ENV['ENVIRONMENT'] ?? null;
        $_ENV['ENVIRONMENT'] = 'prod';
        try {
            $cookie = new \Presentation\Cookies\OAuthTransactionCookie(
                str_repeat('a', 43),
                str_repeat('b', 43),
                new DateTimeImmutable('+10 minutes'),
                'google',
            );
            self::assertStringContainsString('Secure', $cookie->toHeaderValue());
            self::assertStringContainsString('HttpOnly', $cookie->toHeaderValue());
            self::assertStringNotContainsString('Domain=', $cookie->toHeaderValue());
        } finally {
            if ($previous === null) {
                unset($_ENV['ENVIRONMENT']);
            } else {
                $_ENV['ENVIRONMENT'] = $previous;
            }
        }
    }

    public function testStartsServerTransactionBeforeRedirectingToProvider(): void
    {
        $transaction = new OAuthTransaction(
            str_repeat('a', 43),
            'google',
            str_repeat('b', 86),
            str_repeat('c', 43),
            str_repeat('d', 43),
            str_repeat('e', 43),
            new DateTimeImmutable('+10 minutes'),
        );
        $provider = $this->createMock(IdentityProviderInterface::class);
        $provider->method('isOpenIdConnect')->willReturn(true);
        $provider->method('getAuthUrl')->with($transaction)->willReturn(
            new Uri('https://accounts.google.com/o/oauth2/v2/auth?state=' . $transaction->state)
        );
        $factory = $this->createStub(IdentityProviderFactoryInterface::class);
        $factory->method('getIdentityProvider')->with('google')->willReturn($provider);
        $transactions = $this->getMockBuilder(OAuthTransactionStore::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['begin'])
            ->getMock();
        $transactions->expects(self::once())
            ->method('begin')
            ->with('google', true, null)
            ->willReturn($transaction);

        $response = (new OAuthStartRequestHandler($factory, $transactions))->handle(
            (new ServerRequest(uri: '/oauth/start/google'))
                ->withAttribute('provider', 'google')
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertStringStartsWith('https://accounts.google.com/', $response->getHeaderLine('Location'));
        $cookie = $response->getHeaderLine('Set-Cookie');
        self::assertStringContainsString('oauth_tx_', $cookie);
        self::assertStringContainsString('HttpOnly', $cookie);
        self::assertStringContainsString('SameSite=lax', $cookie);
        self::assertStringNotContainsString($transaction->state, $cookie);
    }

    public function testMicrosoftLoginUsesTheGlobalOAuthTransactionAndDoesNotClearAvataworkSession(): void
    {
        $transaction = new OAuthTransaction(
            str_repeat('a', 43),
            'microsoft',
            str_repeat('b', 86),
            str_repeat('c', 43),
            str_repeat('d', 43),
            str_repeat('e', 43),
            new DateTimeImmutable('+10 minutes'),
        );
        $provider = $this->createMock(IdentityProviderInterface::class);
        $provider->method('isOpenIdConnect')->willReturn(true);
        $provider->expects(self::once())->method('getAuthUrl')->with($transaction)->willReturn(
            new Uri('https://login.microsoftonline.com/organizations/oauth2/v2.0/authorize?state=' . $transaction->state),
        );
        $factory = $this->createStub(IdentityProviderFactoryInterface::class);
        $factory->method('getIdentityProvider')->with('microsoft')->willReturn($provider);
        $transactions = $this->getMockBuilder(OAuthTransactionStore::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['begin'])
            ->getMock();
        $transactions->expects(self::once())
            ->method('begin')
            ->with('microsoft', true, null)
            ->willReturn($transaction);

        $response = (new OAuthStartRequestHandler(
            $factory,
            $transactions,
        ))->handle(
            (new ServerRequest(uri: '/oauth/start/microsoft'))
                ->withAttribute('provider', 'microsoft'),
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertStringStartsWith('https://login.microsoftonline.com/', $response->getHeaderLine('Location'));
        $cookies = implode('\n', $response->getHeader('Set-Cookie'));
        self::assertStringContainsString('oauth_tx_', $cookies);
        self::assertStringNotContainsString('user=', $cookies);
        self::assertStringNotContainsString('csrf=', $cookies);
        self::assertStringNotContainsString('Max-Age=0', $cookies);
    }
}
