<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\InvalidPasswordException;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Password;

/**
 * C2-19: an account without a password (identity provider only) answers a
 * password check as slowly as any other. Before this correction the check
 * returned at once, which told an attacker which accounts had no password.
 */
final class PasswordlessAccountTimingTest extends TestCase
{
    public function testAnAccountWithoutAPasswordPaysTheComparison(): void
    {
        $decoy = new ReflectionProperty(UserEntity::class, 'decoyHash');
        $decoy->setValue(null, null);
        $user = new UserEntity(new Email('sso-only@example.test'), new FirstName('Sso'), new LastName('Only'));
        self::assertFalse($user->hasPassword());

        try {
            $user->verifyPassword(new Password('whatever-the-guess-is'));
            self::fail('An account without a password accepted a password.');
        } catch (InvalidPasswordException $exception) {
            self::assertSame(InvalidPasswordException::TYPE_INCORRECT, $exception->getCode());
        }

        $hash = $decoy->getValue();
        self::assertIsString($hash, 'the decoy comparison ran');
        $withPassword = new UserEntity(new Email('owner@example.test'), new FirstName('Own'), new LastName('Er'));
        $withPassword->setPassword(new Password('Correct-Horse-Battery-42'));
        $real = new ReflectionProperty(UserEntity::class, 'passwordHash');
        $realInfo = password_get_info($real->getValue($withPassword)->value);
        self::assertSame($realInfo['algo'], password_get_info($hash)['algo'], 'same algorithm as a real hash');
        self::assertSame($realInfo['options'], password_get_info($hash)['options'], 'same cost as a real hash');
        self::assertFalse(password_verify('whatever-the-guess-is', $hash), 'the decoy matches nothing');
    }

    public function testTheDecoyIsComputedOncePerProcess(): void
    {
        $decoy = new ReflectionProperty(UserEntity::class, 'decoyHash');
        $user = new UserEntity(new Email('sso-only@example.test'), new FirstName('Sso'), new LastName('Only'));

        foreach (['first', 'second'] as $attempt) {
            try {
                $user->verifyPassword(new Password($attempt));
            } catch (InvalidPasswordException) {
            }
            $hashes[] = $decoy->getValue();
        }

        self::assertSame($hashes[0], $hashes[1]);
    }
}
