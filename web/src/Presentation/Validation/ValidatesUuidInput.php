<?php

declare(strict_types=1);

namespace Presentation\Validation;

trait ValidatesUuidInput
{
    private const UUID_PATTERN =
        '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-'
        . '[0-9a-f]{4}-[0-9a-f]{12}\z/Di';

    private function isValidUuidInput(mixed $value): bool
    {
        return is_string($value)
            && preg_match(self::UUID_PATTERN, $value) === 1;
    }
}
