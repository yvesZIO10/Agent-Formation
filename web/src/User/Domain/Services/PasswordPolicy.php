<?php

declare(strict_types=1);

namespace User\Domain\Services;

/**
 * The password rules shared by every place that accepts a password (C2-03):
 * the first administrator, the sign-up, the password change and the reset.
 * Length and byte limits stay in the HTTP validation rules; this policy
 * refuses what a validator cannot see: passwords that everybody tries first.
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 8;
    public const PRODUCTION_MIN_LENGTH = 12;

    /**
     * Bases of the passwords found at the top of every leaked-password list.
     * A candidate is compared once lowercased and stripped of its trailing
     * digits and punctuation, so "Password1234!" is refused like "password".
     */
    private const COMMON_BASES = [
        'password', 'passw0rd', 'pass', 'motdepasse', 'mdp', 'secret', 'admin', 'administrator', 'root',
        'user', 'guest', 'test', 'demo', 'login', 'welcome', 'bienvenue', 'letmein', 'changeme', 'default',
        'qwerty', 'qwertyuiop', 'azerty', 'azertyuiop', 'asdfgh', 'asdfghjkl', 'zxcvbn', 'abc', 'abcdef',
        'iloveyou', 'jetaime', 'monkey', 'dragon', 'master', 'sunshine', 'princess', 'football', 'baseball',
        'soccer', 'superman', 'batman', 'shadow', 'michael', 'jennifer', 'hello', 'bonjour', 'salut',
        'freedom', 'whatever', 'trustno', 'starwars', 'pokemon', 'avatawork', 'portia',
    ];

    /**
     * @param int $minLength MIN_LENGTH, or PRODUCTION_MIN_LENGTH for the first administrator of a production
     * @return string|null The reason the password is refused, null when it is acceptable.
     */
    public function violation(string $password, ?string $email = null, int $minLength = self::MIN_LENGTH): ?string
    {
        if (mb_strlen($password) < $minLength) {
            return sprintf('The password must contain at least %d characters.', $minLength);
        }

        if ($email !== null && mb_strtolower($password) === mb_strtolower(trim($email))) {
            return 'The password must differ from the e-mail address.';
        }

        if ($this->isCommon($password)) {
            return 'This password is too common: choose one that is not on the lists of leaked passwords.';
        }

        return null;
    }

    public function isCommon(string $password): bool
    {
        $base = mb_strtolower(trim($password));
        $base = (string) preg_replace('/[\d\s[:punct:]]+$/u', '', $base);
        $base = (string) preg_replace('/^[\d\s[:punct:]]+/u', '', $base);

        if ($base === '') {
            // Digits or punctuation only: "12345678", "!!!!!!!!".
            return true;
        }

        if (in_array($base, self::COMMON_BASES, true)) {
            return true;
        }

        // One character repeated, or a keyboard row typed twice.
        return count(array_unique(mb_str_split($base))) === 1
            || in_array($base, [str_repeat('qwerty', 2), str_repeat('azerty', 2), str_repeat('abc', 3)], true);
    }
}
