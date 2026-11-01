<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use SensitiveParameter;
use Workspace\Infrastructure\Security\KeyEncryptionKeyProviderInterface;
use Workspace\Infrastructure\Security\WrappedDek;

final class InMemoryKeyEncryptionKeyProvider implements
    KeyEncryptionKeyProviderInterface
{
    /** @param array<int,string> $keys */
    public function __construct(
        private array $keys,
        private int $currentVersion,
    ) {
    }

    public static function oneVersion(): self
    {
        return new self([1 => random_bytes(32)], 1);
    }

    public function addVersion(int $version, string $key): void
    {
        $this->keys[$version] = $key;
    }

    public function useVersion(int $version): void
    {
        $this->currentVersion = $version;
    }

    public function assertReady(): void
    {
        if (
            $this->currentVersion < 1
            || !isset($this->keys[$this->currentVersion])
            || strlen($this->keys[$this->currentVersion]) !== 32
        ) {
            throw new RuntimeException('Test key provider is not ready.');
        }
    }

    public function currentVersion(): int
    {
        $this->assertReady();

        return $this->currentVersion;
    }

    public function wrapDek(
        #[SensitiveParameter] string $dek,
        string $aad,
        int $version,
    ): WrappedDek {
        if ($version !== $this->currentVersion()) {
            throw new RuntimeException('Test key version is not current.');
        }

        $nonce = random_bytes(24);
        $key = $this->keyForVersion($version);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $dek,
            $aad,
            $nonce,
            $key,
        );
        sodium_memzero($key);

        return new WrappedDek($ciphertext, $nonce, $version);
    }

    public function unwrapDek(WrappedDek $wrappedDek, string $aad): string
    {
        $key = $this->keyForVersion($wrappedDek->version);
        $dek = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            $wrappedDek->ciphertext,
            $aad,
            $wrappedDek->nonce,
            $key,
        );
        sodium_memzero($key);
        if (!is_string($dek)) {
            throw new RuntimeException('Test wrapped DEK is invalid.');
        }

        return $dek;
    }

    public function fingerprint(
        #[SensitiveParameter] string $digest,
        string $context,
        int $version,
    ): string {
        $key = $this->keyForVersion($version);
        try {
            return hash_hmac('sha256', $context . "\0" . $digest, $key);
        } finally {
            sodium_memzero($key);
        }
    }

    private function keyForVersion(int $version): string
    {
        if (!isset($this->keys[$version]) || strlen($this->keys[$version]) !== 32) {
            throw new RuntimeException('Test key version is unavailable.');
        }

        return $this->keys[$version];
    }
}
