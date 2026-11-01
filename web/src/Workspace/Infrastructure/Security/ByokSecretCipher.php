<?php

declare(strict_types=1);

namespace Workspace\Infrastructure\Security;

use Easy\Container\Attributes\Inject;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use Workspace\Domain\ValueObjects\ApiKey;
use Workspace\Domain\ValueObjects\ByokProvider;

final class ByokSecretCipher
{
    private const KEY_BYTES = 32;
    private const NONCE_BYTES = 24;
    private const TAG_BYTES = 16;

    public function __construct(
        private KeyEncryptionKeyProviderInterface $keyProvider,
        #[Inject('config.security.byok_legacy_read_enabled')]
        private bool $legacyReadEnabled = false,
    ) {
    }

    public function assertReady(): void
    {
        if (
            !extension_loaded('sodium')
            || !function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')
        ) {
            throw new RuntimeException('BYOK encryption is unavailable.');
        }

        $this->keyProvider->assertReady();
    }

    public function currentVersion(): int
    {
        $this->assertReady();

        return $this->keyProvider->currentVersion();
    }

    public function encrypt(
        string $workspaceId,
        ByokProvider $provider,
        #[SensitiveParameter] string $plaintext,
    ): ApiKey {
        return $this->seal($workspaceId, $provider->value, $plaintext);
    }

    /**
     * Encrypts a secret bound to a caller-chosen context instead of a provider,
     * e.g. `mcp:{connectionId}:{userId}`, so two records of one workspace cannot
     * trade envelopes. A provider's own context stays `openai`/`anthropic`.
     */
    public function encryptFor(
        string $workspaceId,
        string $context,
        #[SensitiveParameter] string $plaintext,
    ): ApiKey {
        $this->assertCustomContext($context);

        return $this->seal($workspaceId, $context, $plaintext);
    }

    public function decryptFor(string $workspaceId, string $context, ApiKey $key): ?string
    {
        $this->assertCustomContext($context);

        return $key->isEncrypted() ? $this->open($workspaceId, $context, $key) : null;
    }

    private function assertCustomContext(string $context): void
    {
        if (!str_contains($context, ':') || ByokProvider::tryFrom($context) !== null) {
            throw new RuntimeException('A custom BYOK context must be namespaced.');
        }
    }

    private function seal(
        string $workspaceId,
        string $provider,
        #[SensitiveParameter] string $plaintext,
    ): ApiKey {
        $this->assertReady();
        $plaintext = trim($plaintext);
        if ($plaintext === '') {
            throw new RuntimeException('An empty BYOK secret cannot be encrypted.');
        }

        $version = $this->keyProvider->currentVersion();
        $dek = random_bytes(self::KEY_BYTES);
        $nonce = random_bytes(self::NONCE_BYTES);

        try {
            $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                $plaintext,
                $this->aad($workspaceId, $provider, $version, 'secret'),
                $nonce,
                $dek,
            );
            $wrappedDek = $this->keyProvider->wrapDek(
                $dek,
                $this->aad($workspaceId, $provider, $version, 'dek'),
                $version,
            );
            if ($wrappedDek->version !== $version) {
                throw new RuntimeException('The BYOK key version is invalid.');
            }
            $fingerprint = $this->fingerprint(
                $workspaceId,
                $provider,
                $plaintext,
                $version,
            );

            return ApiKey::encrypted(
                base64_encode($ciphertext),
                base64_encode($nonce),
                base64_encode($wrappedDek->ciphertext),
                base64_encode($wrappedDek->nonce),
                $wrappedDek->version,
                $fingerprint,
            );
        } finally {
            sodium_memzero($dek);
        }
    }

    public function decrypt(
        string $workspaceId,
        ByokProvider $provider,
        ApiKey $key,
    ): ?string {
        if (!$key->isEncrypted()) {
            if ($this->legacyReadEnabled && $key->hasLegacyPlaintext()) {
                return $key->legacyValueForMigration();
            }

            return null;
        }

        return $this->open($workspaceId, $provider->value, $key);
    }

    private function open(string $workspaceId, string $provider, ApiKey $key): string
    {
        $this->assertReady();
        $version = $key->getVersion();
        if ($version === null || $version < 1) {
            throw new RuntimeException('The BYOK envelope is invalid.');
        }

        $ciphertext = $this->decode($key->getCiphertext(), self::TAG_BYTES + 1);
        $nonce = $this->decode($key->getNonce(), self::NONCE_BYTES, true);
        $wrappedDek = $this->decode(
            $key->getWrappedDek(),
            self::KEY_BYTES + self::TAG_BYTES,
            true,
        );
        $wrappedDekNonce = $this->decode(
            $key->getWrappedDekNonce(),
            self::NONCE_BYTES,
            true,
        );
        $dek = null;

        try {
            $dek = $this->keyProvider->unwrapDek(
                new WrappedDek($wrappedDek, $wrappedDekNonce, $version),
                $this->aad($workspaceId, $provider, $version, 'dek'),
            );
            if (!is_string($dek) || strlen($dek) !== self::KEY_BYTES) {
                throw new RuntimeException('The BYOK envelope cannot be authenticated.');
            }

            $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                $ciphertext,
                $this->aad($workspaceId, $provider, $version, 'secret'),
                $nonce,
                $dek,
            );
            if (!is_string($plaintext) || $plaintext === '') {
                throw new RuntimeException('The BYOK envelope cannot be authenticated.');
            }

            $fingerprint = $key->getFingerprint();
            if (
                !is_string($fingerprint)
                || preg_match('/\A[a-f0-9]{64}\z/', $fingerprint) !== 1
                || !hash_equals(
                    $fingerprint,
                    $this->fingerprint(
                        $workspaceId,
                        $provider,
                        $plaintext,
                        $version,
                    ),
                )
            ) {
                sodium_memzero($plaintext);
                throw new RuntimeException('The BYOK envelope cannot be authenticated.');
            }

            return $plaintext;
        } catch (Throwable $exception) {
            if ($exception instanceof RuntimeException) {
                throw $exception;
            }

            throw new RuntimeException(
                'The BYOK envelope cannot be authenticated.',
                previous: $exception,
            );
        } finally {
            if (is_string($dek)) {
                sodium_memzero($dek);
            }
        }
    }

    private function aad(
        string $workspaceId,
        string $provider,
        int $version,
        string $purpose,
    ): string {
        return implode("\0", [
            'avatawork/byok/envelope/v1',
            $purpose,
            strtolower($workspaceId),
            $provider,
            (string) $version,
        ]);
    }

    private function fingerprint(
        string $workspaceId,
        string $provider,
        #[SensitiveParameter] string $plaintext,
        int $version,
    ): string {
        $digest = hash(
            'sha256',
            $workspaceId . "\0" . $provider . "\0" . $plaintext,
            true,
        );

        try {
            return $this->keyProvider->fingerprint(
                $digest,
                $workspaceId . "\0" . $provider,
                $version,
            );
        } finally {
            sodium_memzero($digest);
        }
    }

    private function decode(
        ?string $encoded,
        int $expectedBytes,
        bool $exact = false,
    ): string {
        if ($encoded === null || $encoded === '') {
            throw new RuntimeException('The BYOK envelope is incomplete.');
        }

        $decoded = base64_decode($encoded, true);
        if (
            !is_string($decoded)
            || ($exact && strlen($decoded) !== $expectedBytes)
            || (!$exact && strlen($decoded) < $expectedBytes)
        ) {
            throw new RuntimeException('The BYOK envelope is invalid.');
        }

        return $decoded;
    }
}
