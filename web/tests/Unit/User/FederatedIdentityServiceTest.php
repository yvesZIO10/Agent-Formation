<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\FederatedIdentityEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Infrastructure\SSO\Exceptions\AccountLinkRequiresReauthenticationException;
use User\Infrastructure\SSO\Exceptions\UnverifiedProviderEmailException;
use User\Infrastructure\SSO\FederatedIdentityProfile;
use User\Infrastructure\SSO\FederatedIdentityService;
use User\Infrastructure\SSO\OAuthTransaction;

final class FederatedIdentityServiceTest extends TestCase
{
    public function testRejectsUnverifiedProviderEmailBeforeDatabaseMutation(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');
        $service = new FederatedIdentityService(
            $this->createStub(Dispatcher::class),
            $em,
        );

        $this->expectException(UnverifiedProviderEmailException::class);
        $service->resolve(
            'google',
            new FederatedIdentityProfile('sub', 'person@example.com', 'A', 'User', false),
            $this->transaction('google'),
        );
    }

    public function testExistingEmailIsNotAutomaticallyLinkedToNewSubject(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $em = $this->entityManager($repository);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->willReturn($this->user('person@example.com'));

        $this->expectException(AccountLinkRequiresReauthenticationException::class);
        (new FederatedIdentityService($dispatcher, $em))->resolve(
            'google',
            new FederatedIdentityProfile('new-sub', 'person@example.com', 'A', 'User', true),
            $this->transaction('google'),
        );
    }

    public function testProviderAndSubjectResolveAlreadyLinkedUser(): void
    {
        $user = $this->user('person@example.com');
        $identity = new FederatedIdentityEntity(
            'google',
            'stable-subject',
            $user,
            'person@example.com',
        );
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())
            ->method('findOneBy')
            ->with(['provider' => 'google', 'subject' => 'stable-subject'])
            ->willReturn($identity);
        $em = $this->entityManager($repository);
        $em->expects(self::never())->method('persist');

        $resolved = (new FederatedIdentityService(
            $this->createStub(Dispatcher::class),
            $em,
        ))->resolve(
            'google',
            new FederatedIdentityProfile(
                'stable-subject',
                'renamed@example.com',
                'A',
                'User',
                true,
            ),
            $this->transaction('google'),
        );

        self::assertSame($user, $resolved);
    }

    public function testDisabledRegistrationCannotCreateFederatedAccount(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $em = $this->entityManager($repository);
        $em->expects(self::never())->method('persist');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->willThrowException(new UserNotFoundException(new Email('new@example.com')));

        $this->expectException(AccountLinkRequiresReauthenticationException::class);
        (new FederatedIdentityService($dispatcher, $em))->resolve(
            'google',
            new FederatedIdentityProfile(
                'new-subject',
                'new@example.com',
                'New',
                'User',
                true,
            ),
            $this->transaction('google'),
            ['registration_allowed' => false],
        );
    }

    public function testUnverifiedMicrosoftEmailCreatesNoAccountAndLooksUpNoAddress(): void
    {
        // Any tenant can put someone else's address in `email`: an account
        // from it, or the answer « this address has an account », is refused.
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $em = $this->entityManager($repository);
        $em->expects(self::never())->method('persist');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->expectException(UnverifiedProviderEmailException::class);
        (new FederatedIdentityService($dispatcher, $em))->resolve(
            'microsoft',
            new FederatedIdentityProfile('tenant:object', 'existing@example.test', 'A', 'User', false),
            $this->transaction('microsoft'),
        );
    }

    public function testUnverifiedMicrosoftEmailIsNotLinkedToTheSignedInAccount(): void
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $em = $this->entityManager($repository);
        $em->expects(self::never())->method('persist');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $user = $this->user('member@example.test');

        $this->expectException(UnverifiedProviderEmailException::class);
        (new FederatedIdentityService($dispatcher, $em))->resolve(
            'microsoft',
            new FederatedIdentityProfile('tenant:object', 'member@example.test', 'A', 'User', false),
            $this->transaction('microsoft', $user),
        );
    }

    public function testLinkedMicrosoftIdentityWithoutEmailClaimStillSignsIn(): void
    {
        $user = $this->user('verified@example.test');
        $identity = new FederatedIdentityEntity('microsoft', 'tenant:object', $user, 'verified@example.test');
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($identity);

        $resolved = (new FederatedIdentityService($this->createStub(Dispatcher::class), $this->entityManager($repository)))->resolve(
            'microsoft',
            new FederatedIdentityProfile('tenant:object', '', 'A', 'User', false),
            $this->transaction('microsoft'),
        );

        self::assertSame($user, $resolved);
        self::assertSame('verified@example.test', $identity->getEmailAtLink());
    }

    public function testMicrosoftStableSubjectRemainsUsableWhenContactEmailChanges(): void
    {
        $user = $this->user('verified@example.test');
        $identity = new FederatedIdentityEntity('microsoft', 'tenant:object', $user, 'old@example.test');
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())->method('findOneBy')
            ->with(['provider' => 'microsoft', 'subject' => 'tenant:object'])->willReturn($identity);
        $em = $this->entityManager($repository);
        $em->expects(self::never())->method('persist');

        $resolved = (new FederatedIdentityService($this->createStub(Dispatcher::class), $em))->resolve(
            'microsoft',
            new FederatedIdentityProfile('tenant:object', 'new@example.test', 'A', 'User', false),
            $this->transaction('microsoft'),
        );

        self::assertSame($user, $resolved);
        self::assertSame('verified@example.test', $user->getEmail()->value);
    }

    private function entityManager(EntityRepository $repository): EntityManagerInterface
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $em->method('wrapInTransaction')
            ->willReturnCallback(static fn(callable $callback): mixed => $callback());
        return $em;
    }

    private function transaction(string $provider, ?UserEntity $linking = null): OAuthTransaction
    {
        return new OAuthTransaction(
            str_repeat('a', 43),
            $provider,
            str_repeat('b', 86),
            str_repeat('c', 43),
            str_repeat('d', 43),
            str_repeat('e', 43),
            new DateTimeImmutable('+10 minutes'),
            $linking === null ? OAuthTransaction::INTENT_LOGIN : OAuthTransaction::INTENT_LINK,
            $linking?->getId(),
        );
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(
            new Email($email),
            new FirstName('A'),
            new LastName('User'),
        );
    }
}
