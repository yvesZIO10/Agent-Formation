<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Config;

use RuntimeException;

final class ProductionConfigurationGuard
{
    public static function assertSafe(
        string $environment,
        bool $debugging,
        bool $caching,
        string $jwtSecret,
        string $auditKeyring = '{}',
        int $auditKeyVersion = 0,
    ): void {
        if (strtolower(trim($environment)) !== 'prod') {
            return;
        }

        if ($debugging) {
            throw new RuntimeException(
                'Unsafe production configuration: DEBUG must be disabled.'
            );
        }

        if (!$caching) {
            throw new RuntimeException(
                'Unsafe production configuration: CACHE must be enabled.'
            );
        }

        if (strlen($jwtSecret) < 32) {
            throw new RuntimeException(
                'Unsafe production configuration: JWT_TOKEN must contain at least 32 characters.'
            );
        }

        $keys = json_decode($auditKeyring, true);
        $encodedKey = is_array($keys)
            ? ($keys[(string) $auditKeyVersion] ?? null)
            : null;
        $key = is_string($encodedKey)
            ? base64_decode($encodedKey, true)
            : false;
        if (
            $auditKeyVersion < 1
            || !is_string($key)
            || strlen($key) < 32
        ) {
            throw new RuntimeException(
                'Unsafe production configuration: the security audit keyring is invalid.'
            );
        }
    }
}
