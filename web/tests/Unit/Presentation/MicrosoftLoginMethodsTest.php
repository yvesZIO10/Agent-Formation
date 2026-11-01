<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Presentation\Jwt\UserJwt;
use Presentation\RequestHandlers\Api\Account\DeleteMicrosoftLoginMethodRequestHandler;
use Presentation\RequestHandlers\Api\Account\StartMicrosoftLoginMethodLinkRequestHandler;
use Presentation\Security\AuthenticationContext;
use User\Domain\Entities\FederatedIdentityEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Password;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;
use User\Infrastructure\SSO\OAuthTransactionStore;

final class MicrosoftLoginMethodsTest extends TestCase
{
    /** @dataProvider accountOrigins */
    public function testAWorkingPasswordAllowsUnlinkWithARecentSessionRegardlessOfAccountOrigin(bool $managed): void
    {
        $user = $this->user($managed, true);
        self::assertTrue($user->verifyPassword(new Password('test-only-valid-password')));
        $identity = new FederatedIdentityEntity('microsoft', 'test-tenant:test-subject', $user, 'member@example.test');
        $em = $this->entityManager($user, [$identity]);
        $em->expects(self::once())->method('remove')->with($identity);
        $em->expects(self::once())->method('flush');
        $response = (new DeleteMicrosoftLoginMethodRequestHandler($em))->handle($this->request($user));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('unlinked', json_decode((string) $response->getBody(), true)['status']);
        self::assertTrue($user->hasPassword());
        self::assertSame($managed, $user->isMicrosoftManaged());
    }

    public static function accountOrigins(): array
    {
        return ['local' => [false], 'Microsoft managed with local password' => [true]];
    }

    public function testOldSessionFailsAsReauthenticationRatherThanLastLoginMethod(): void
    {
        $user = $this->user(true, true);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('getRepository');
        $em->expects(self::never())->method('remove');
        try {
            (new DeleteMicrosoftLoginMethodRequestHandler($em))->handle($this->request($user, time() - 601));
            self::fail('A fresh login is required.');
        } catch (HttpException $error) {
            self::assertSame(StatusCode::FORBIDDEN, $error->statusCode);
            self::assertSame('reauthentication_required', $error->errorCode);
        }
    }

    /** @dataProvider nonCookieMethods */
    public function testNonCookieAuthenticationCannotRemoveLoginMethods(string $method): void
    {
        $user = $this->user(true, true);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('remove');
        try {
            (new DeleteMicrosoftLoginMethodRequestHandler($em))->handle(
                $this->request($user)->withAttribute(AuthenticationContext::class, new AuthenticationContext($method, new UserJwt($user))));
            self::fail('Browser reauthentication is required.');
        } catch (HttpException $error) {
            self::assertSame('reauthentication_required', $error->errorCode);
        }
    }

    public static function nonCookieMethods(): array
    {
        return [[AuthenticationContext::BEARER], [AuthenticationContext::API_KEY]];
    }

    public function testTheOnlyLoginMethodCannotBeRemovedEvenWithARecentSession(): void
    {
        $user = $this->user(true, false);
        $identity = new FederatedIdentityEntity('microsoft', 'test-tenant:test-subject', $user, 'member@example.test');
        $em = $this->entityManager($user, [$identity]);
        $em->expects(self::never())->method('remove');
        $em->expects(self::never())->method('flush');
        try {
            (new DeleteMicrosoftLoginMethodRequestHandler($em))->handle($this->request($user));
            self::fail('The last login method must be retained.');
        } catch (HttpException $error) {
            self::assertSame(StatusCode::UNPROCESSABLE_ENTITY, $error->statusCode);
            self::assertSame('last_login_method', $error->errorCode);
        }
    }

    public function testAlreadyUnlinkedMicrosoftIsIdempotentWithARecentSession(): void
    {
        $user = $this->user(true, true);
        $em = $this->entityManager($user, []);
        $em->expects(self::never())->method('remove');
        $response = (new DeleteMicrosoftLoginMethodRequestHandler($em))->handle($this->request($user));
        self::assertSame('not_linked', json_decode((string) $response->getBody(), true)['status']);
    }

    public function testLinkingAlsoRetainsItsRecentSessionGuard(): void
    {
        $user = $this->user(true, true);
        $providers = $this->createMock(IdentityProviderFactoryInterface::class);
        $providers->expects(self::never())->method('getIdentityProvider');
        $transactions = $this->getMockBuilder(OAuthTransactionStore::class)->disableOriginalConstructor()->getMock();
        $transactions->expects(self::never())->method('begin');
        try {
            (new StartMicrosoftLoginMethodLinkRequestHandler($providers, $transactions))->handle($this->request($user, time() - 601));
            self::fail('A fresh login is required before linking.');
        } catch (HttpException $error) {
            self::assertSame('reauthentication_required', $error->errorCode);
        }
    }

    private function user(bool $managed, bool $password): UserEntity
    {
        $user = $managed
            ? UserEntity::microsoftManaged(new FirstName('Member'), new LastName('Test'), new Email('member@example.test'))
            : new UserEntity(new Email('member@example.test'), new FirstName('Member'), new LastName('Test'));
        if ($password) { $user->setPassword(new Password('test-only-valid-password')); }
        return $user;
    }

    private function request(UserEntity $user, ?int $issuedAt = null): ServerRequest
    {
        return (new ServerRequest(uri: '/api/account/login-methods/microsoft', method: 'DELETE'))
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute(AuthenticationContext::class, new AuthenticationContext(
                AuthenticationContext::COOKIE, new UserJwt($user, issuedAt: $issuedAt),
            ));
    }

    private function entityManager(UserEntity $user, array $identities): EntityManagerInterface
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->with(['user' => $user, 'provider' => 'microsoft'])->willReturn($identities[0] ?? null);
        $repository->method('findBy')->with(['user' => $user])->willReturn($identities);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->with(FederatedIdentityEntity::class)->willReturn($repository);
        return $em;
    }
}
