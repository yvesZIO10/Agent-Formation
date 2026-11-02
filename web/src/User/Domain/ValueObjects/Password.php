<?php

declare(strict_types=1);

namespace User\Domain\ValueObjects;

use InvalidArgumentException;

class Password
{
    public const MAX_BYTES = 128;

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
