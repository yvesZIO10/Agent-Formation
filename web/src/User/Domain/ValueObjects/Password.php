<?php

declare(strict_types=1);

namespace User\Domain\ValueObjects;

use InvalidArgumentException;

class Password
{
    /** Accepted when checking a password, so a longer one set before still works. */
    public const MAX_BYTES = 128;

    /** What the hash reads: a new password may not be longer. */
    public const HASHED_BYTES = 72;

    public readonly null|string $value;

    public function __construct(?string $value = null)
    {
        if ($value !== null && strlen($value) > self::MAX_BYTES) {
            throw new InvalidArgumentException(
                'Password exceeds the maximum supported length.'
            );
        }

        if ($value !== null && str_contains($value, "\0")) {
            throw new InvalidArgumentException(
                'Password contains an unsupported null byte.'
            );
        }

        $this->value = $value;
    }
}
