<?php

declare(strict_types=1);

namespace Presentation\Validation\Rules;

use Somnambulist\Components\Validation\Rule;
use User\Domain\Services\PasswordPolicy;

/**
 * Validation rule `uncommon_password` (C2-03): refuses the passwords that
 * top the leaked-password lists. Registered by the Validator, so every
 * form that accepts a password applies the same policy with one word.
 */
final class UncommonPassword extends Rule
{
    protected string $message = 'This password is too common: choose one that is not on the lists of leaked passwords.';

    public function __construct(private PasswordPolicy $policy = new PasswordPolicy())
    {
    }

    public function check(mixed $value): bool
    {
        return !is_string($value) || !$this->policy->isCommon($value);
    }
}
