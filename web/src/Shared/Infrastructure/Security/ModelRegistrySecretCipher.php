<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Security;

use JsonException;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use Workspace\Infrastructure\Security\KeyEncryptionKeyProviderInterface;
use Workspace\Infrastructure\Security\WrappedDek;

final class ModelRegistrySecretCipher
{
    public const FORMAT = 'avatawork.model-registry.envelope.v1';

    private const KEY_BYTES = 32;
    private const NONCE_BYTES = 24;
    private const TAG_BYTES = 16;

    public function __construct(
        private KeyEncryptionKeyProviderInterface $keyProvider,
    ) {
    }

    /**
     * @param array<string,mixed> $registry
     * @return array<string,mixed>
     */
    public function encrypt(#[SensitiveParameter] array $registry): array
    {
        $this->assertReady();
        try {
            $plaintext = json_encode(
                $registry,
                JSON_THROW_ON_ERROR
                    | JSON_UNESCAPED_SLASHES
                    | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException $exception) {
            throw new RuntimeException(
                'The model registry cannot be encrypted.',
                previous: $exception,
            );
        }

        $version = $this->keyProvider->currentVersion();
        $dek = random_bytes(self::KEY_BYTES);
        $nonce = random_bytes(self::NONCE_BYTES);

        try {
            $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                $plaintext,
                $this->aad('secret', $version),
                $nonce,
                $dek,
            );
            $wrapped = $this->keyProvider->wrapDek(
                $dek,
                $this->aad('dek', $version),
                $version,
            );

            return [
                '_format' => self::FORMAT,
                'key_version' => $wrapped->version,
                'ciphertext' => base64_encode($ciphertext),
                'nonce' => base64_encode($nonce),
                'wrapped_dek' => base64_encode($wrapped->ciphertext),
                'wrapped_dek_nonce' => base64_encode($wrapped->nonce),
            ];
        } finally {
            sodium_memzero($plaintext);
            sodium_memzero($dek);
        }
    }

    /**
     * @param array<string,mixed> $envelope
     * @return array<string,mixed>
     */
    public function decrypt(#[SensitiveParameter] array $envelope): array
    {
        if (!$this->isEnvelope($envelope)) {
            throw new RuntimeException('The model registry envelope is invalid.');
        }
        $this->assertReady();

        [
            $version,
            $ciphertext,
            $nonce,
            $wrappedDek,
            $wrappedNonce,
        ] = $this->decodeEnvelope($envelope);

        return $this->decryptPayload(
            $version,
            $ciphertext,
            $nonce,
            $wrappedDek,
            $wrappedNonce,
        );
    }

    /** @param array<string,mixed> $envelope */
    private function decodeEnvelope(array $envelope): array
    {
        $version = filter_var(
            $envelope['key_version'] ?? null,
            FILTER_VALIDATE_INT,
        );
        if (!is_int($version) || $version < 1) {
            throw new RuntimeException('The model registry envelope is invalid.');
        }

        return [
            $version,
            $this->decodeMinimum(
                $envelope['ciphertext'] ?? null,
                self::TAG_BYTES + 1,
            ),
            $this->decodeExact(
                $envelope['nonce'] ?? null,
                self::NONCE_BYTES,
            ),
            $this->decodeExact(
                $envelope['wrapped_dek'] ?? null,
                self::KEY_BYTES + self::TAG_BYTES,
            ),
            $this->decodeExact(
                $envelope['wrapped_dek_nonce'] ?? null,
                self::NONCE_BYTES,
            ),
        ];
    }

    /** @return array<string,mixed> */
    private function decryptPayload(
        int $version,
        string $ciphertext,
        string $nonce,
        string $wrappedDek,
        string $wrappedNonce,
    ): array {
        $dek = null;
        $plaintext = null;
        try {
            $dek = $this->keyProvider->unwrapDek(
                new WrappedDek($wrappedDek, $wrappedNonce, $version),
                $this->aad('dek', $version),
            );
            $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                $ciphertext,
                $this->aad('secret', $version),
                $nonce,
                $dek,
            );
            if (!is_string($plaintext) || $plaintext === '') {
                throw new RuntimeException(
                    'The model registry envelope cannot be authenticated.',
                );
            }

            return $this->decodePlaintext($plaintext);
        } catch (RuntimeException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'The model registry envelope cannot be authenticated.',
                previous: $exception,
            );
        } finally {
            $this->clear($plaintext);
            $this->clear($dek);
        }
    }

    /** @return array<string,mixed> */
    private function decodePlaintext(string $plaintext): array
    {
        $decoded = json_decode(
            $plaintext,
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        if (!is_array($decoded)) {
            throw new RuntimeException('The model registry payload is invalid.');
        }

        return $decoded;
    }

    /** @param array<string,mixed> $value */
    public function isEnvelope(array $value): bool
    {
        return ($value['_format'] ?? null) === self::FORMAT;
    }

    private function assertReady(): void
    {
        if (
            !extension_loaded('sodium')
            || !function_exists(
                'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt',
            )
        ) {
            throw new RuntimeException(
                'Model registry encryption is unavailable.',
            );
        }
        $this->keyProvider->assertReady();
    }

    private function aad(string $purpose, int $version): string
    {
        return implode("\0", [
            self::FORMAT,
            $purpose,
            (string) $version,
        ]);
    }

    private function decodeMinimum(mixed $value, int $minimumLength): string
    {
        $decoded = $this->decodeBase64($value);
        if (strlen($decoded) < $minimumLength) {
            throw new RuntimeException('The model registry envelope is invalid.');
        }

        return $decoded;
    }

    private function decodeExact(mixed $value, int $length): string
    {
        $decoded = $this->decodeBase64($value);
        if (strlen($decoded) !== $length) {
            throw new RuntimeException('The model registry envelope is invalid.');
        }

        return $decoded;
    }

    private function decodeBase64(mixed $value): string
    {
        if (!is_string($value)) {
            throw new RuntimeException('The model registry envelope is invalid.');
        }
        $decoded = base64_decode($value, true);
        if (!is_string($decoded)) {
            throw new RuntimeException('The model registry envelope is invalid.');
        }

        return $decoded;
    }

    private function clear(mixed &$value): void
    {
        if (is_string($value)) {
            sodium_memzero($value);
        }
    }
}
