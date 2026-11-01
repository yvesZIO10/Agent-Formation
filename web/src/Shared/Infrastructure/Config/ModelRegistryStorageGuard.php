<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Config;

use JsonException;
use RuntimeException;
use Shared\Infrastructure\Security\ModelRegistrySecretCipher;

final class ModelRegistryStorageGuard
{
    public function assertSafe(
        string $root,
        string $environment,
        bool $legacyReadEnabled,
    ): void {
        if (strtolower(trim($environment)) !== 'prod') {
            return;
        }

        $path = \Shared\Infrastructure\Services\ModelRegistry::storedPath($root);
        if (!is_file($path)) {
            return;
        }

        try {
            $stored = json_decode(
                (string) file_get_contents($path),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $exception) {
            throw new RuntimeException(
                'The model registry storage is invalid.',
                previous: $exception,
            );
        }
        if (!is_array($stored)) {
            throw new RuntimeException('The model registry storage is invalid.');
        }

        if (($stored['_format'] ?? null) === ModelRegistrySecretCipher::FORMAT) {
            return;
        }

        if (!$legacyReadEnabled && $this->containsSecrets($stored)) {
            throw new RuntimeException(
                'Plaintext model registry secrets are forbidden in production.',
            );
        }
    }

    /** @param array<string,mixed> $registry */
    public function containsSecrets(array $registry): bool
    {
        $directory = $registry['directory'] ?? null;
        if (!is_array($directory)) {
            return false;
        }

        foreach ($directory as $service) {
            if (is_array($service) && $this->serviceContainsSecret($service)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $service */
    private function serviceContainsSecret(array $service): bool
    {
        if ($this->isConfiguredSecret($service['api_key'] ?? null)) {
            return true;
        }

        foreach ($service['headers'] ?? [] as $header) {
            if (
                is_array($header)
                && $this->isConfiguredSecret($header['value'] ?? null)
            ) {
                return true;
            }
        }

        return false;
    }

    private function isConfiguredSecret(mixed $value): bool
    {
        return is_string($value) && $value !== '';
    }
}
