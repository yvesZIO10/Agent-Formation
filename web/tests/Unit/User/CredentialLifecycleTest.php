<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Shared\Domain\Exceptions\InvalidValueException;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\InvalidTokenException;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Password;
use User\Domain\ValueObjects\PasswordHash;

/** What a credential change leaves behind: no API key, no live recovery link, no truncated password. */
final class CredentialLifecycleTest extends TestCase
{
    private const PASSWORD = 'first-password-1';

    public function testEndingTheSessionsAlsoRevokesTheApiKey(): void
    {
        $user = $this->user();
        $user->generateApiKey();

        $user->revokeSessions();

        self::assertTrue($user->getApiKey()->isRevoked());
    }

    public function testNewPasswordRevokesTheApiKeyAndThePendingRecoveryLink(): void
    {
        $user = $this->user();
        $user->generateApiKey();
        $link = $user->generateRecoveryToken();

        $user->updatePassword(new Password(self::PASSWORD), new Password('second-password-2'));

        self::assertTrue($user->getApiKey()->isRevoked());
        self::assertNull($user->getRecoveryTokenExpiresAt());
        $this->expectException(InvalidTokenException::class);
        $user->validateRecoveryToken($link);
    }

    public function testPasswordResetRevokesTheApiKey(): void
    {
        $user = $this->user();
        $user->generateApiKey();

        $user->resetPassword($user->generateRecoveryToken(), new Password('second-password-2'));

        self::assertTrue($user->getApiKey()->isRevoked());
    }

    public function testNewEmailDropsTheRecoveryLinkSentToTheOldOne(): void
    {
        $user = $this->user();
        $link = $user->generateRecoveryToken();

        $user->updateEmail(new Email('new-address@example.test'), new Password(self::PASSWORD));

        $this->expectException(InvalidTokenException::class);
        $user->validateRecoveryToken($link);
    }

    public function testPasswordLongerThanWhatTheHashReadsIsRefused(): void
    {
        $user = $this->user();
        $user->setPassword(new Password(str_repeat('a', 72)));

        // 37 accented letters are 74 bytes: bcrypt would ignore the last two.
        $this->expectException(InvalidValueException::class);
        $user->setPassword(new Password(str_repeat('é', 37)));
    }

    public function testAnOlderHashIsUpgradedOnASuccessfulCheck(): void
    {
        $user = $this->user();
        $hash = new ReflectionProperty(UserEntity::class, 'passwordHash');
        $hash->setValue($user, new PasswordHash(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4])));

        $user->verifyPassword(new Password(self::PASSWORD));

        $upgraded = (string) $hash->getValue($user)->value;
        self::assertFalse(password_needs_rehash($upgraded, PASSWORD_DEFAULT));
        self::assertTrue(password_verify(self::PASSWORD, $upgraded));
    }

    public function testTheRecoveryLinkWorksOnceAndKeepsItsDeadline(): void
    {
        $user = $this->user();
        $now = new DateTimeImmutable('2026-07-15T12:00:00+00:00');
        $link = $user->generateRecoveryToken($now);

        $fresh = $user->exchangeRecoveryToken($link, $now->modify('+5 minutes'));

        self::assertSame('2026-07-15T12:30:00+00:00', $user->getRecoveryTokenExpiresAt()?->format(DATE_ATOM));
        self::assertTrue($user->validateRecoveryToken($fresh, $now->modify('+6 minutes')));
        $this->expectException(InvalidTokenException::class);
        $user->exchangeRecoveryToken($link, $now->modify('+6 minutes'));
    }

    private function user(): UserEntity
    {
        $user = new UserEntity(
            new Email('credentials@example.test'),
            new FirstName('Awa'),
            new LastName('Tester'),
        );
        $user->setPassword(new Password(self::PASSWORD));

        return $user;
    }
}
