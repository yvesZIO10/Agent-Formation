<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use DateTimeImmutable;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Cookies\OAuthTransactionCookie;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\AuthCallbackRequestHandler;
use Shared\Infrastructure\IpService;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Infrastructure\SSO\Exceptions\InvalidOAuthTransactionException;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;
use User\Infrastructure\SSO\IdentityProviderInterface;
use User\Infrastructure\SSO\OAuthTransaction;
use User\Infrastructure\SSO\OAuthTransactionStore;

final class OAuthCallbackSecurityTest extends TestCase
{
    public function testStateIsMandatoryBeforeProviderIsCalled(): void
    {
        $factory = $this->createMock(IdentityProviderFactoryInterface::class);
        $factory->expects(self::never())->method('getIdentityProvider');
        $transactions = $this->storeMock();
        $transactions->expects(self::never())->method('consume');

        $response = $this->handler($factory, $transactions)->handle(
            (new ServerRequest(uri: '/auth/google'))
                ->withAttribute('provider', 'google')
                ->withQueryParams(['code' => 'authorization-code'])
        );

        self::assertSame('/login?error=sso', $response->getHeaderLine('Location'));
    }

    public function testInvalidOrReplayedTransactionNeverReachesProvider(): void
    {
        $transaction = $this->transaction();
        $provider = $this->createMock(IdentityProviderInterface::class);
        $provider->expects(self::never())->method('getUser');
        $factory = $this->createStub(IdentityProviderFactoryInterface::class);
        $factory->method('getIdentityProvider')->willReturn($provider);
        $transactions = $this->storeMock();
        $transactions->method('consume')->willThrowException(
            new InvalidOAuthTransactionException('replayed')
        );

        $response = $this->handler($factory, $transactions)->handle(
            $this->callbackRequest($transaction)
        );

        self::assertSame('/login?error=sso', $response->getHeaderLine('Location'));
        self::assertStringContainsString('Max-Age=0', $response->getHeaderLine('Set-Cookie'));
    }

    public function testValidTransactionIsBoundToProviderAndAuthenticates(): void
    {
        $_ENV['JWT_TOKEN'] = str_repeat('test-key-', 8);
        $transaction = $this->transaction();
        $user = $this->user('person@example.com');
        $provider = $this->createMock(IdentityProviderInterface::class);
        $provider->expects(self::once())
            ->method('getUser')
            ->with('authorization-code', $transaction, self::isType('array'))
            ->willReturn($user);
        $factory = $this->createStub(IdentityProviderFactoryInterface::class);
        $factory->method('getIdentityProvider')->with('google')->willReturn($provider);
        $transactions = $this->storeMock();
        $transactions->expects(self::once())
            ->method('consume')
            ->with(
                $transaction->state,
                'google',
                $transaction->browserBinding,
            )
            ->willReturn($transaction);

        $response = $this->handler($factory, $transactions)->handle(
            $this->callbackRequest($transaction)
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/app', $response->getHeaderLine('Location'));
        self::assertSame('', (string) $response->getBody());
        self::assertStringContainsString('user=', $response->getHeaderLine('Set-Cookie'));
        self::assertStringContainsString('csrf=', implode(';', $response->getHeader('Set-Cookie')));
        self::assertStringContainsString('Max-Age=0', implode(';', $response->getHeader('Set-Cookie')));
    }

    public function testAccountLinkCallbackRequiresSameAuthenticatedUser(): void
    {
        $intendedUser = $this->user('owner@example.com');
        $otherUser = $this->user('other@example.com');
        $transaction = $this->transaction($intendedUser);
        $provider = $this->createMock(IdentityProviderInterface::class);
        $provider->method('supportsAccountLinking')->willReturn(true);
        $provider->expects(self::never())->method('getUser');
        $factory = $this->createStub(IdentityProviderFactoryInterface::class);
        $factory->method('getIdentityProvider')->willReturn($provider);
        $transactions = $this->storeMock();
        $transactions->method('consume')->willReturn($transaction);

        $request = $this->callbackRequest($transaction)
            ->withAttribute(UserEntity::class, $otherUser);
        $response = $this->handler($factory, $transactions)->handle($request);

        self::assertSame('/login?error=sso', $response->getHeaderLine('Location'));
    }

    public function testDisabledAccountsArePropagatedBeforeIdentityResolution(): void
    {
        $transaction = $this->transaction();
        $provider = $this->createMock(IdentityProviderInterface::class);
        $provider->expects(self::once())
            ->method('getUser')
            ->with(
                'authorization-code',
                $transaction,
                self::callback(static function (array $params): bool {
                    return ($params['registration_allowed'] ?? null) === false;
                })
            )
            ->willReturn($this->user('person@example.com'));
        $factory = $this->createStub(IdentityProviderFactoryInterface::class);
        $factory->method('getIdentityProvider')->willReturn($provider);
        $transactions = $this->storeMock();
        $transactions->method('consume')->willReturn($transaction);

        $response = $this->handler($factory, $transactions, false)->handle(
            $this->callbackRequest($transaction)
        );

        self::assertSame('/login', $response->getHeaderLine('Location'));
    }

    private function handler(
        IdentityProviderFactoryInterface $factory,
        OAuthTransactionStore $transactions,
        bool $userAccountsEnabled = true,
    ): AuthCallbackRequestHandler {
        $ipService = $this->createStub(IpService::class);
        $ipService->method('getIpInfo')->willReturn(null);
        return new AuthCallbackRequestHandler(
            $factory,
            $transactions,
            $ipService,
            $userAccountsEnabled,
        );
    }

    private function storeMock(): OAuthTransactionStore
    {
        return $this->getMockBuilder(OAuthTransactionStore::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['consume'])
            ->getMock();
    }

    private function callbackRequest(OAuthTransaction $transaction): ServerRequest
    {
        return (new ServerRequest(uri: '/auth/google'))
            ->withAttribute('provider', 'google')
            ->withAttribute(ClientIpMiddleware::class, '127.0.0.1')
            ->withQueryParams([
                'code' => 'authorization-code',
                'state' => $transaction->state,
            ])
            ->withCookieParams([
                OAuthTransactionCookie::nameForState($transaction->state)
                    => $transaction->browserBinding,
            ]);
    }

    private function transaction(?UserEntity $linkUser = null): OAuthTransaction
    {
        return new OAuthTransaction(
            str_repeat('a', 43),
            'google',
            str_repeat('b', 86),
            str_repeat('c', 43),
            str_repeat('d', 43),
            str_repeat('e', 43),
            new DateTimeImmutable('+10 minutes'),
            $linkUser === null ? OAuthTransaction::INTENT_LOGIN : OAuthTransaction::INTENT_LINK,
            $linkUser?->getId(),
        );
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(
            new Email($email),
            new FirstName('OAuth'),
            new LastName('User'),
        );
    }
}
