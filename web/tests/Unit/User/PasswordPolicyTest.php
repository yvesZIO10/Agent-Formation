<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use PHPUnit\Framework\TestCase;
use User\Domain\Services\PasswordPolicy;

/**
 * C2-03: one password policy for the administrator, the sign-up, the
 * password change and the reset. It refuses the passwords everybody tries
 * first, whatever digits or punctuation are appended.
 */
final class PasswordPolicyTest extends TestCase
{
    /** @dataProvider commonPasswords */
    public function testACommonPasswordIsRefused(string $password): void
    {
        $policy = new PasswordPolicy();

        self::assertTrue($policy->isCommon($password), $password);
        self::assertNotNull($policy->violation($password));
    }

    /** @return iterable<string, array{string}> */
    public static function commonPasswords(): iterable
    {
        yield 'password' => ['password'];
        yield 'password1234' => ['password1234'];
        yield 'Password2026!' => ['Password2026!'];
        yield 'P@ssw0rd style base' => ['passw0rd!!'];
        yield 'motdepasse' => ['motdepasse123'];
        yield 'azertyuiop' => ['azertyuiop'];
        yield 'qwerty twice' => ['qwertyqwerty'];
        yield 'admin' => ['admin12345'];
        yield 'welcome' => ['Welcome2026'];
        yield 'product name' => ['Avatawork2026!'];
        yield 'digits only' => ['123456789012'];
        yield 'one repeated character' => ['aaaaaaaaaaaa'];
        yield 'punctuation only' => ['!!!!!!!!!!'];
    }

    /** @dataProvider acceptablePasswords */
    public function testAnUncommonPasswordIsAccepted(string $password): void
    {
        $policy = new PasswordPolicy();

        self::assertFalse($policy->isCommon($password), $password);
        self::assertNull($policy->violation($password, 'owner@example.test', PasswordPolicy::PRODUCTION_MIN_LENGTH));
    }

    /** @return iterable<string, array{string}> */
    public static function acceptablePasswords(): iterable
    {
        yield 'passphrase' => ['Correct-Horse-Battery-42'];
        yield 'random' => ['x7Gq!pL2mZ9vT4wB'];
        yield 'french sentence' => ['Les mouettes volent bas ce soir'];
        yield 'contains a common word' => ['mypasswordisnotthisone'];
    }

    public function testLengthDependsOnTheEnvironment(): void
    {
        $policy = new PasswordPolicy();

        $production = PasswordPolicy::PRODUCTION_MIN_LENGTH;

        self::assertNull($policy->violation('Kx9!tR2m'));
        self::assertNotNull($policy->violation('Kx9!tR2'), '7 characters');
        self::assertNotNull($policy->violation('Kx9!tR2mQw7', null, $production), '11 characters in production');
        self::assertNull($policy->violation('Kx9!tR2mQw7z', null, $production));
    }

    public function testThePasswordMayNotBeTheEmailAddress(): void
    {
        $policy = new PasswordPolicy();

        self::assertNotNull($policy->violation('Owner@Example.Test', 'owner@example.test'));
        self::assertNull($policy->violation('Owner@Example.Test', 'other@example.test'));
    }

    public function testTheReasonNeverRepeatsThePassword(): void
    {
        $policy = new PasswordPolicy();

        foreach (['password1234', 'short', 'owner@example.test'] as $password) {
            $reason = (string) $policy->violation($password, 'owner@example.test');
            self::assertStringNotContainsString($password, $reason);
        }
    }
}
