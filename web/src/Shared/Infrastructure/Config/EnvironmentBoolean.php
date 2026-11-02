<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Config;

use RuntimeException;

final class EnvironmentBoolean
{
    public static function read(string $name, bool $default = false): bool
    {
        return self::parse(env($name, $default), $name);
    }

    public static function parse(mixed $value, string $name = 'boolean flag'): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) && ($value === 0 || $value === 1)) {
            return $value === 1;
        }

        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                '1', 'true', 'on', 'yes' => true,
                '0', 'false', 'off', 'no' => false,
                default => throw self::invalid($name),
            };
        }

        throw self::invalid($name);
    }

    private static function invalid(string $name): RuntimeException
    {
        return new RuntimeException(sprintf(
            'Invalid boolean environment flag: %s.',
            $name
        ));
    }
}
