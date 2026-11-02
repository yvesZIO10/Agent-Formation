<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use ReflectionClass;
use Somnambulist\Components\Validation\Factory;

/**
 * C2-03: the `uncommon_password` rule is available to every form through
 * the application Validator, and every form that sets a password uses it.
 */
final class UncommonPasswordRuleTest extends TestCase
{
    private const RULE = 'required|string|min:8|max:128|regex:/\A[^\x00]*\z/D|uncommon_password';

    /** @dataProvider commonPasswords */
    public function testACommonPasswordFailsTheValidation(string $password): void
    {
        try {
            (new Validator(new Factory()))->validate(['password' => $password], ['password' => self::RULE]);
            self::fail($password . ' was accepted.');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('too common', $exception->getMessage());
            self::assertStringNotContainsString($password, $exception->getMessage());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function commonPasswords(): iterable
    {
        yield 'password1234' => ['password1234'];
        yield 'Azertyuiop!' => ['Azertyuiop!'];
        yield 'digits' => ['1234567890'];
    }

    public function testAnUncommonPasswordPassesTheValidation(): void
    {
        (new Validator(new Factory()))
            ->validate(['password' => 'Correct-Horse-Battery-42'], ['password' => self::RULE]);

        self::assertTrue(true);
    }

    public function testTheSignupRefusesThePasswordEqualToTheEmail(): void
    {
        $this->expectException(ValidationException::class);

        (new Validator(new Factory()))->validate(
            ['email' => 'owner@example.test', 'password' => 'owner@example.test'],
            ['email' => 'required|email', 'password' => self::RULE . '|different:email'],
        );
    }

    /** @dataProvider formsThatSetAPassword */
    public function testEveryFormThatSetsAPasswordUsesTheRule(string $class): void
    {
        $source = (string) file_get_contents((string) (new ReflectionClass($class))->getFileName());

        self::assertStringContainsString('uncommon_password', $source, $class);
    }

    /** @return iterable<string, array{class-string}> */
    public static function formsThatSetAPassword(): iterable
    {
        yield 'sign-up' => [\Presentation\RequestHandlers\Api\Auth\SignupRequestHandler::class];
        yield 'password change' => [\Presentation\RequestHandlers\Api\Account\ChangePasswordRequestHandler::class];
        yield 'password reset' => [\Presentation\Security\PasswordResetRequestGuard::class];
        yield 'administration user creation' => [
            \Presentation\RequestHandlers\Admin\Api\Users\CreateUserRequestHandler::class,
        ];
    }
}
