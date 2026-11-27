<?php

declare(strict_types=1);

namespace Option\Infrastructure\Security;

use Easy\Container\Attributes\Inject;
use Option\Application\OptionSecretPolicy;
use Option\Domain\ValueObjects\Key;
use Option\Domain\ValueObjects\Value;
use SensitiveParameter;

final class OptionStorageCodec
{
    private bool $legacyReadEnabled;

    public function __construct(
        private OptionSecretPolicy $secretPolicy,
        private OptionSecretCipher $cipher,
        private OptionPlaintextValueEditor $editor,
        #[Inject('config.security.option_secret_legacy_read_enabled')]
        mixed $configuredLegacyRead,
    ) {
        $this->legacyReadEnabled = $configuredLegacyRead === true;
    }

    public function encode(Key $key, #[SensitiveParameter] Value $plain): Value
    {
        $value = $plain->value;
        if ($value === null || $value === '') {
            return $plain;
        }

        // Fail-closed invariant: never allow a masking sentinel to overwrite a real secret in storage.
        $decoded = json_decode($value, true);
        $candidate = is_array($decoded) ? $decoded : $value;
        if ($this->containsSentinelValue($candidate, ['option', ...$this->keyPath($key)])) {
            throw new OptionStorageException('Refusing to persist a secret sentinel.');
        }

        if (!$this->containsConfiguredSecrets($key, $value)) {
            return $plain;
        }

        return new Value($this->cipher->encrypt($key->value, $value));
    }

    public function decode(Key $key, #[SensitiveParameter] Value $stored): Value
    {
        $value = $stored->value;
        if ($value === null || $value === '') {
            return $stored;
        }

        if ($this->cipher->isEnvelope($value)) {
            return new Value($this->cipher->decrypt($key->value, $value));
        }

        if (
            !$this->legacyReadEnabled
            && $this->containsConfiguredSecrets($key, $value)
        ) {
            throw new OptionStorageException(
                'Plaintext option secrets are disabled.',
            );
        }

        return $stored;
    }

    public function merge(
        Key $key,
        #[SensitiveParameter] Value $stored,
        #[SensitiveParameter] Value $submitted,
    ): Value {
        return $this->encode(
            $key,
            new Value($this->editor->merge(
                $this->decode($key, $stored)->value,
                $submitted->value,
            )),
        );
    }

    public function deleteNested(
        Key $key,
        #[SensitiveParameter] Value $stored,
        string $path,
    ): Value {
        return $this->encode(
            $key,
            new Value($this->editor->deleteNested(
                $this->decode($key, $stored)->value,
                $path,
            )),
        );
    }

    public function containsConfiguredSecrets(Key $key, ?string $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        $decoded = json_decode($value, true);
        $candidate = is_array($decoded) ? $decoded : $value;

        return $this->containsSecretValue(
            $candidate,
            ['option', ...$this->keyPath($key)],
        );
    }

    public function isEnvelope(Value $value): bool
    {
        return $this->cipher->isEnvelope($value->value);
    }

    public function keyVersion(Value $value): int
    {
        return $this->cipher->keyVersion((string) $value->value);
    }

    public function currentVersion(): int
    {
        return $this->cipher->currentVersion();
    }

    /** @param list<string> $path */
    private function containsSentinelValue(mixed $value, array $path): bool
    {
        if (
            $this->secretPolicy->isSecretPath($path)
            && $this->secretPolicy->isSentinel($value)
        ) {
            return true;
        }

        if (!is_array($value)) {
            return false;
        }

        foreach ($value as $key => $nested) {
            if ($this->containsSentinelValue($nested, [...$path, (string) $key])) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $path */
    private function containsSecretValue(mixed $value, array $path): bool
    {
        if (
            $this->secretPolicy->isSecretPath($path)
            && $this->hasConfiguredValue($value)
        ) {
            return true;
        }

        if (!is_array($value)) {
            return false;
        }

        foreach ($value as $key => $nested) {
            if (
                $this->containsSecretValue(
                    $nested,
                    [...$path, (string) $key],
                )
            ) {
                return true;
            }
        }

        return false;
    }

    private function hasConfiguredValue(mixed $value): bool
    {
        if (is_string($value)) {
            return trim($value) !== '';
        }
        if (is_array($value)) {
            return $value !== [];
        }

        return $value !== null && $value !== false;
    }

    /** @return non-empty-list<string> */
    private function keyPath(Key $key): array
    {
        $segments = preg_split(
            '/[.\[\]]+/',
            $key->value,
            -1,
            PREG_SPLIT_NO_EMPTY,
        );
        if (!is_array($segments) || $segments === []) {
            return [$key->value];
        }

        return array_values($segments);
    }
}
