<?php

declare(strict_types=1);

namespace Option\Application;

use InvalidArgumentException;

final class OptionSecretPolicy
{
    public const SENTINEL = '__SECRET_CONFIGURED__';

    /**
     * Values emitted by historical demo-only templates. They are accepted as
     * preservation markers so that saving an old open form cannot overwrite a
     * configured secret.
     */
    private const LEGACY_SENTINELS = [
        'hidden-in-demo',
        'hidden in demo',
    ];

    /** @var array<string,true> */
    private const SECRET_KEYS = [
        'access_token' => true,
        'api_key' => true,
        'api_secret_key' => true,
        'api_token' => true,
        'app_secret' => true,
        'auth_token' => true,
        'bearer_token' => true,
        'client_secret' => true,
        'encryption_key' => true,
        'password' => true,
        'passphrase' => true,
        'private_key' => true,
        'refresh_token' => true,
        'reference_key' => true,
        'secret' => true,
        'secret_access_key' => true,
        'secret_key' => true,
        'service_account_key' => true,
        'signing_key' => true,
        'signing_secret' => true,
        'token' => true,
        'webhook_secret' => true,
    ];

    /**
     * @param array<string|int,mixed> $optionMap
     * @return array<string|int,mixed>
     */
    public function mask(array $optionMap): array
    {
        return $this->maskValue($optionMap, []);
    }

    /**
     * Replaces submitted sentinels with the matching current values. A marker
     * without a current secret is rejected instead of ever being persisted.
     *
     * @param array<string|int,mixed> $submitted
     * @param array<string|int,mixed> $current
     * @return array<string|int,mixed>
     */
    public function preserveSubmittedSecrets(
        array $submitted,
        array $current
    ): array {
        $restored = $this->restoreValue(
            $submitted,
            $current,
            ['option']
        );

        if (!is_array($restored)) {
            throw new InvalidArgumentException('Invalid option payload.');
        }

        return $restored;
    }

    /** @param list<string> $path */
    public function isSecretPath(array $path): bool
    {
        if ($path === []) {
            return false;
        }

        $key = $this->normalizeKey($path[array_key_last($path)]);

        if (isset(self::SECRET_KEYS[$key])) {
            return true;
        }

        return str_ends_with($key, '_api_key')
            || str_ends_with($key, '_secret')
            || str_ends_with($key, '_secret_key')
            || str_ends_with($key, '_secret_access_key')
            || str_ends_with($key, '_password')
            || str_ends_with($key, '_token')
            || str_ends_with($key, '_private_key')
            || str_ends_with($key, '_passphrase');
    }

    /**
     * @param array<string|int,mixed> $values
     * @param list<string> $path
     * @return array<string|int,mixed>
     */
    private function maskValue(array $values, array $path): array
    {
        $masked = [];

        foreach ($values as $key => $value) {
            $valuePath = [...$path, (string) $key];

            if ($this->isSecretPath($valuePath)) {
                // A stored marker is not a secret, and restoreValue already
                // refuses to preserve one. Reporting it as configured left the
                // screen saying « a value is saved » over a value that cannot
                // be kept: the form sent the marker back, the save was refused,
                // and nothing on the page explained why. Shown as empty, the
                // field asks for the secret again, which is the only way out.
                if ($this->isSentinel($value)) {
                    $masked[$key] = '';
                    continue;
                }

                $masked[$key] = $this->hasConfiguredValue($value)
                    ? self::SENTINEL
                    : $value;
                continue;
            }

            $masked[$key] = is_array($value)
                ? $this->maskValue($value, $valuePath)
                : $value;
        }

        return $masked;
    }

    /** @param list<string> $path */
    private function restoreValue(
        mixed $submitted,
        mixed $current,
        array $path
    ): mixed {
        if ($this->isSentinel($submitted)) {
            $optionPath = implode('.', $path);

            if (!$this->isSecretPath($path)) {
                throw new InvalidArgumentException(
                    "Secret sentinel is not allowed for {$optionPath}."
                );
            }

            if (!$this->hasConfiguredValue($current) || $this->isSentinel($current)) {
                throw new InvalidArgumentException(
                    "No configured secret exists for {$optionPath}."
                );
            }

            return $current;
        }

        if (is_object($submitted)) {
            $submitted = (array) $submitted;
        }

        if (!is_array($submitted)) {
            return $submitted;
        }

        if (is_object($current)) {
            $current = (array) $current;
        }
        $currentValues = is_array($current) ? $current : [];
        $restored = [];

        foreach ($submitted as $key => $value) {
            $restored[$key] = $this->restoreValue(
                $value,
                $currentValues[$key] ?? null,
                [...$path, (string) $key]
            );
        }

        return $restored;
    }

    private function hasConfiguredValue(mixed $value): bool
    {
        if (is_string($value)) {
            return $value !== '';
        }

        if (is_array($value)) {
            return $value !== [];
        }

        return $value !== null && $value !== false;
    }

    public function isSentinel(mixed $value): bool
    {
        return is_string($value)
            && (
                hash_equals(self::SENTINEL, $value)
                || in_array($value, self::LEGACY_SENTINELS, true)
            );
    }

    private function normalizeKey(string $key): string
    {
        $key = preg_replace('/(?<!^)[A-Z]/', '_$0', $key) ?? $key;
        $key = str_replace(['-', ' '], '_', $key);

        return strtolower($key);
    }
}
