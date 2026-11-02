<?php

declare(strict_types=1);

namespace Option\Infrastructure\Security;

use InvalidArgumentException;

final class OptionSecretMigrationMode
{
    private const ALLOWED = ['dry-run', 'migrate', 'verify', 'rekey'];

    public readonly string $value;

    public function __construct(string $value)
    {
        $value = strtolower(trim($value));
        if (!in_array($value, self::ALLOWED, true)) {
            throw new InvalidArgumentException('Invalid migration mode.');
        }
        $this->value = $value;
    }
}
