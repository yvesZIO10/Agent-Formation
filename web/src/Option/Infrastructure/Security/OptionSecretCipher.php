<?php

declare(strict_types=1);

namespace Option\Infrastructure\Security;

use JsonException;
use SensitiveParameter;
use Throwable;
use Workspace\Infrastructure\Security\KeyEncryptionKeyProviderInterface;
use Workspace\Infrastructure\Security\WrappedDek;

final class OptionSecretCipher
{
    public const FORMAT = 'avatawork.option.envelope.v1';

    private const KEY_BYTES = 32;
    private const NONCE_BYTES = 24;
    private const TAG_BYTES = 16;

    public function __construct(
        private KeyEncryptionKeyProviderInterface $keyProvider,
    ) {
    }

    public function encrypt(
        string $optionKey,
        #[SensitiveParameter] string $plaintext,
    ): string {
        $this->assertReady();
        if ($plaintext === '') {
            throw new OptionStorageException(
                'An empty option secret cannot be encrypted.',
            );
        }

        $version = $this->keyProvider->currentVersion();
        $dek = random_bytes(self::KEY_BYTES);
        $nonce = random_bytes(self::NONCE_BYTES);

        try {
            $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                $plaintext,
                $this->aad($optionKey, 'secret', $version),
                $nonce,
                $dek,
            );
            $wrapped = $this->keyProvider->wrapDek(
                $dek,
                $this->aad($optionKey, 'dek', $version),
                $version,
            );
            if ($wrapped->version !== $version) {
                throw new OptionStorageException(
                    'The option key version is invalid.',
                );
            }

            return json_encode(
                [
                    '_format' => self::FORMAT,
                    'key_version' => $version,
                    'ciphertext' => base64_encode($ciphertext),
                    'nonce' => base64_encode($nonce),
                    'wrapped_dek' => base64_encode($wrapped->ciphertext),
                    'wrapped_dek_nonce' => base64_encode($wrapped->nonce),
                ],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
            );
        } catch (JsonException $exception) {
            throw new OptionStorageException(
                'The option secret envelope cannot be encoded.',
                previous: $exception,
            );
        } finally {
            sodium_memzero($dek);
        }
    }

    public function decrypt(
        string $optionKey,
        #[SensitiveParameter] string $encodedEnvelope,
    ): string {
        $envelope = $this->parseEnvelope($encodedEnvelope);
        $this->assertReady();

        $version = filter_var(
            $envelope['key_version'] ?? null,
            FILTER_VALIDATE_INT,
        );
        if (!is_int($version) || $version < 1) {
            throw new OptionStorageException(
                'The option secret envelope is invalid.',
            );
        }

        $ciphertext = $this->decodeMinimum(
            $envelope['ciphertext'] ?? null,
            self::TAG_BYTES + 1,
        );
        $nonce = $this->decodeExact(
            $envelope['nonce'] ?? null,
            self::NONCE_BYTES,
        );
        $wrappedDek = $this->decodeExact(
            $envelope['wrapped_dek'] ?? null,
            self::KEY_BYTES + self::TAG_BYTES,
        );
        $wrappedNonce = $this->decodeExact(
            $envelope['wrapped_dek_nonce'] ?? null,
            self::NONCE_BYTES,
        );

        $dek = null;
        try {
            $dek = $this->keyProvider->unwrapDek(
                new WrappedDek($wrappedDek, $wrappedNonce, $version),
                $this->aad($optionKey, 'dek', $version),
            );
            $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                $ciphertext,
                $this->aad($optionKey, 'secret', $version),
                $nonce,
                $dek,
            );
            if (!is_string($plaintext) || $plaintext === '') {
                throw new OptionStorageException(
                    'The option secret envelope cannot be authenticated.',
                );
            }

            return $plaintext;
        } catch (Throwable $exception) {
            if ($exception instanceof OptionStorageException) {
                throw $exception;
            }
            throw new OptionStorageException(
                'The option secret envelope cannot be authenticated.',
                previous: $exception,
            );
        } finally {
            if (is_string($dek)) {
                sodium_memzero($dek);
            }
        }
    }

    public function isEnvelope(?string $value): bool
    {
        if (!is_string($value) || $value === '') {
            return false;
        }

        try {
            $decoded = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        return is_array($decoded)
            && ($decoded['_format'] ?? null) === self::FORMAT;
    }

    public function keyVersion(string $value): int
    {
        $envelope = $this->parseEnvelope($value);
        $version = filter_var(
            $envelope['key_version'] ?? null,
            FILTER_VALIDATE_INT,
        );
        if (!is_int($version) || $version < 1) {
            throw new OptionStorageException(
                'The option secret envelope is invalid.',
            );
        }

        return $version;
    }

    public function currentVersion(): int
    {
        $this->assertReady();
        return $this->keyProvider->currentVersion();
    }

    /** @return array<string,mixed> */
    private function parseEnvelope(string $value): array
    {
        try {
            $decoded = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new OptionStorageException(
                'The option secret envelope is invalid.',
                previous: $exception,
            );
        }
        if (
            !is_array($decoded)
            || ($decoded['_format'] ?? null) !== self::FORMAT
        ) {
            throw new OptionStorageException(
                'The option secret envelope is invalid.',
            );
        }

        return $decoded;
    }

    private function assertReady(): void
    {
        if (
            !extension_loaded('sodium')
            || !function_exists(
                'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt',
            )
        ) {
            throw new OptionStorageException(
                'Option secret encryption is unavailable.',
            );
        }
        $this->keyProvider->assertReady();
    }

    private function aad(
        string $optionKey,
        string $purpose,
        int $version,
    ): string {
        return implode("\0", [
            self::FORMAT,
            strtolower(trim($optionKey)),
            $purpose,
            (string) $version,
        ]);
    }

    private function decodeMinimum(mixed $value, int $minimumLength): string
    {
        if (!is_string($value)) {
            throw new OptionStorageException(
                'The option secret envelope is invalid.',
            );
        }
        $decoded = base64_decode($value, true);
        if (
            !is_string($decoded)
            || strlen($decoded) < $minimumLength
        ) {
            throw new OptionStorageException(
                'The option secret envelope is invalid.',
            );
        }

        return $decoded;
    }

    private function decodeExact(mixed $value, int $expectedLength): string
    {
        if (!is_string($value)) {
            throw new OptionStorageException(
                'The option secret envelope is invalid.',
            );
        }
        $decoded = base64_decode($value, true);
        if (!is_string($decoded) || strlen($decoded) !== $expectedLength) {
            throw new OptionStorageException(
                'The option secret envelope is invalid.',
            );
        }

        return $decoded;
    }
}
