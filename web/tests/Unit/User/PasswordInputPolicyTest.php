<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Somnambulist\Components\Validation\Factory;
use User\Domain\ValueObjects\Password;

final class PasswordInputPolicyTest extends TestCase
{
    public function testMaximumLengthPasswordIsAccepted(): void
    {
        $value = str_repeat('a', Password::MAX_BYTES);

        self::assertSame($value, (new Password($value))->value);
    }

    public function testOversizedPasswordIsRejectedByDomainBoundary(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Password(str_repeat('a', Password::MAX_BYTES + 1));
    }

    public function testNullByteIsRejectedByDomainBoundary(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Password("valid-prefix\0suffix");
    }

    /** @dataProvider invalidRequestPasswords */
    public function testHttpValidationRejectsUnsafePassword(string $password): void
    {
        $validator = new Validator(new Factory());

        $this->expectException(ValidationException::class);
        $validator->validate(
            ['password' => $password],
            [
                'password' => 'required|string|min:8|max:128'
                    . '|regex:/\A[^\x00]*\z/D',
            ],
        );
    }

    public static function invalidRequestPasswords(): iterable
    {
        yield 'too short' => ['short'];
        yield 'too long' => [str_repeat('a', Password::MAX_BYTES + 1)];
        yield 'null byte' => ["secure-pass\0word"];
    }
}
