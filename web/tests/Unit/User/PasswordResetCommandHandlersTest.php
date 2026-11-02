<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Doctrine\ORM\OptimisticLockException;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use User\Application\CommandHandlers\CreatePasswordRecoveryCommandHandler;
use User\Application\CommandHandlers\ResetPasswordCommandHandler;
use User\Application\Commands\CreatePasswordRecoveryCommand;
use User\Application\Commands\ResetPasswordCommand;
use User\Domain\Entities\UserEntity;
use User\Domain\Events\PasswordRecoveryCreatedEvent;
use User\Domain\Events\UserPasswordUpdatedEvent;
use User\Domain\Exceptions\InvalidTokenException;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Password;
use User\Domain\ValueObjects\Status;

/**
 * US-104: password recovery and reset, from the request to the saved
 * password. The recovery link is single-use.
 */
final class PasswordResetCommandHandlersTest extends TestCase
{
    private const OLD_PASSWORD = 'Former-Passphrase-2026!';
    private const NEW_PASSWORD = 'Brand-New-Passphrase-2026!';

    /** @var list<object> */
    private array $events = [];

    private int $flushes = 0;

    public function testRecoveryStoresTheTokenBeforeTheLinkIsSent(): void
    {
        $user = $this->user();

        $this->recoveryHandler($user)->handle(new CreatePasswordRecoveryCommand('recovery@example.test'));

        self::assertSame(1, $this->flushes);
        self::assertCount(1, $this->events);
        self::assertInstanceOf(PasswordRecoveryCreatedEvent::class, $this->events[0]);
        self::assertNotNull($user->getRecoveryToken()->value);
        self::assertNotNull($user->getRecoveryTokenExpiresAt());
    }

    public function testInactiveAccountGetsNoRecoveryLink(): void
    {
        $user = $this->user();
        $user->setStatus(Status::INACTIVE);

        try {
            $this->recoveryHandler($user)->handle(new CreatePasswordRecoveryCommand('recovery@example.test'));
            self::fail('A recovery link was created for an inactive account.');
        } catch (UserNotFoundException) {
            // Same answer as for an unknown account.
        }

        self::assertSame([], $this->events);
        self::assertSame(0, $this->flushes);
        self::assertNull($user->getRecoveryToken()->value);
    }

    public function testUnknownAccountGetsNoRecoveryLink(): void
    {
        $repository = $this->createMock(UserRepositoryInterface::class);
        $repository->method('ofEmail')->willThrowException(new UserNotFoundException(new Email('nobody@example.test')));
        $repository->expects(self::never())->method('flush');

        $this->expectException(UserNotFoundException::class);

        (new CreatePasswordRecoveryCommandHandler($repository, $this->dispatcher()))
            ->handle(new CreatePasswordRecoveryCommand('nobody@example.test'));
    }

    public function testValidTokenChangesThePasswordAndRevokesSessions(): void
    {
        $user = $this->user();
        $token = $user->generateRecoveryToken();
        $sessions = $user->getSessionVersion();

        $this->resetHandler($user)->handle(new ResetPasswordCommand($user, (string) $token->value, self::NEW_PASSWORD));

        self::assertTrue($user->verifyPassword(new Password(self::NEW_PASSWORD)));
        self::assertGreaterThan($sessions, $user->getSessionVersion());
        self::assertNull($user->getRecoveryToken()->value);
        self::assertSame(1, $this->flushes);
        self::assertInstanceOf(UserPasswordUpdatedEvent::class, $this->events[0]);
    }

    public function testTokenCannotBeUsedTwice(): void
    {
        $user = $this->user();
        $token = $user->generateRecoveryToken();
        $handler = $this->resetHandler($user);
        $handler->handle(new ResetPasswordCommand($user, (string) $token->value, self::NEW_PASSWORD));

        try {
            $handler->handle(new ResetPasswordCommand($user, (string) $token->value, 'Attacker-Passphrase-2026!'));
            self::fail('A recovery token was accepted twice.');
        } catch (InvalidTokenException) {
            // Expected.
        }

        self::assertTrue($user->verifyPassword(new Password(self::NEW_PASSWORD)));
        self::assertCount(1, $this->events);
    }

    public function testWrongTokenChangesNothing(): void
    {
        $user = $this->user();
        $user->generateRecoveryToken();

        try {
            $this->resetHandler($user)->handle(
                new ResetPasswordCommand($user, str_repeat('a', 43), self::NEW_PASSWORD),
            );
            self::fail('A wrong recovery token was accepted.');
        } catch (InvalidTokenException) {
            // Expected.
        }

        self::assertTrue($user->verifyPassword(new Password(self::OLD_PASSWORD)));
        self::assertSame(0, $this->flushes);
        self::assertSame([], $this->events);
    }

    public function testConcurrentResetWithTheSameTokenIsRefused(): void
    {
        $user = $this->user();
        $token = $user->generateRecoveryToken();
        $repository = $this->createMock(UserRepositoryInterface::class);
        // Another request consumed the token first: the version column moved.
        $repository->method('flush')->willThrowException(new OptimisticLockException('stale', $user));

        try {
            (new ResetPasswordCommandHandler($repository, $this->dispatcher()))
                ->handle(new ResetPasswordCommand($user, (string) $token->value, self::NEW_PASSWORD));
            self::fail('The losing request of a concurrent reset was accepted.');
        } catch (InvalidTokenException $exception) {
            self::assertInstanceOf(OptimisticLockException::class, $exception->getPrevious());
        }

        self::assertSame([], $this->events);
    }

    private function recoveryHandler(UserEntity $user): CreatePasswordRecoveryCommandHandler
    {
        return new CreatePasswordRecoveryCommandHandler($this->repository($user), $this->dispatcher());
    }

    private function resetHandler(UserEntity $user): ResetPasswordCommandHandler
    {
        return new ResetPasswordCommandHandler($this->repository($user), $this->dispatcher());
    }

    private function repository(UserEntity $user): UserRepositoryInterface
    {
        $repository = $this->createMock(UserRepositoryInterface::class);
        $repository->method('ofEmail')->willReturn($user);
        $repository->method('ofUniqueKey')->willReturn($user);
        $repository->method('flush')->willReturnCallback(function (): void {
            $this->flushes++;
        });

        return $repository;
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $event): object {
            $this->events[] = $event;

            return $event;
        });

        return $dispatcher;
    }

    private function user(): UserEntity
    {
        $user = new UserEntity(new Email('recovery@example.test'), new FirstName('Recovery'), new LastName('Tester'));
        $user->setPassword(new Password(self::OLD_PASSWORD));
        $user->setStatus(Status::ACTIVE);

        return $user;
    }
}
