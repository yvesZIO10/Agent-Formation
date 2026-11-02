<?php

declare(strict_types=1);

namespace Workspace\Infrastructure\Security;

use Easy\Container\Attributes\Inject;
use JsonException;
use RuntimeException;
use SensitiveParameter;

/**
 * Local/staging keyring backed by environment configuration.
 *
 * OPTION_KEK_KEYRING is a JSON object whose positive integer keys are versions
 * and whose values are strict base64 encodings of 32 random bytes.
 */
final class EnvironmentKeyEncryptionKeyProvider implements
    KeyEncryptionKeyProviderInterface
{
    /** @var null|array<int,string> */
    private ?array $keys = null;

    public function __construct(
        #[Inject('config.security.byok_kek_keyring')]
        private string $encodedKeyring = '{}',
        #[Inject('config.security.byok_kek_current_version')]
        private int $configuredCurrentVersion = 0,
        #[Inject('config.security.byok_kek_keyring_file')]
        private string $keyringFile = '',
        #[Inject('config.security.byok_kek_local_auto_initialize')]
        private bool $localAutoInitialize = false,
    ) {
    }

    public function assertReady(): void
    {
        $keys = $this->keys();
        if (
            $this->configuredCurrentVersion < 1
            || !isset($keys[$this->configuredCurrentVersion])
        ) {
            throw new RuntimeException('The BYOK keyring is not ready.');
        }
    }

    public function currentVersion(): int
    {
        $this->assertReady();

        return $this->configuredCurrentVersion;
    }

    public function wrapDek(
        #[SensitiveParameter] string $dek,
        string $aad,
        int $version,
    ): WrappedDek {
        if ($version !== $this->currentVersion() || strlen($dek) !== 32) {
            throw new RuntimeException('The BYOK key wrapping request is invalid.');
        }

        $nonce = random_bytes(24);
        $key = $this->keyForVersion($version);
        try {
            $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                $dek,
                $aad,
                $nonce,
                $key,
            );
        } finally {
            sodium_memzero($key);
        }

        return new WrappedDek($ciphertext, $nonce, $version);
    }

    public function unwrapDek(WrappedDek $wrappedDek, string $aad): string
    {
        $key = $this->keyForVersion($wrappedDek->version);
        try {
            $dek = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                $wrappedDek->ciphertext,
                $aad,
                $wrappedDek->nonce,
                $key,
            );
        } finally {
            sodium_memzero($key);
        }

        if (!is_string($dek) || strlen($dek) !== 32) {
            throw new RuntimeException('The BYOK envelope cannot be authenticated.');
        }

        return $dek;
    }

    public function fingerprint(
        #[SensitiveParameter] string $digest,
        string $context,
        int $version,
    ): string {
        $key = $this->keyForVersion($version);
        $fingerprintKey = hash_hmac(
            'sha256',
            'avatawork/byok/fingerprint-key/v1',
            $key,
            true,
        );
        sodium_memzero($key);

        try {
            return hash_hmac(
                'sha256',
                $context . "\0" . $digest,
                $fingerprintKey,
            );
        } finally {
            sodium_memzero($fingerprintKey);
        }
    }

    private function keyForVersion(int $version): string
    {
        $keys = $this->keys();
        if ($version < 1 || !isset($keys[$version])) {
            throw new RuntimeException('The requested BYOK key version is unavailable.');
        }

        return $keys[$version];
    }

    /** @return array<int,string> */
    private function keys(): array
    {
        if ($this->keys !== null) {
            return $this->keys;
        }

        $encodedKeyring = trim($this->encodedKeyring);
        $loadedFromLocalFile = false;
        if ($encodedKeyring === '' || $encodedKeyring === '{}') {
            $encodedKeyring = $this->readLocalKeyring();
            $loadedFromLocalFile = $encodedKeyring !== '';
        }

        if ($encodedKeyring === '' && $this->localAutoInitialize) {
            $encodedKeyring = $this->initializeLocalKeyring();
            $loadedFromLocalFile = true;
        }

        if ($encodedKeyring === '') {
            $encodedKeyring = '{}';
        }

        try {
            $configured = json_decode(
                $encodedKeyring,
                true,
                16,
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $exception) {
            throw new RuntimeException(
                'The BYOK keyring configuration is invalid.',
                previous: $exception,
            );
        }

        if (!is_array($configured)) {
            throw new RuntimeException('The BYOK keyring configuration is invalid.');
        }

        $keys = [];
        foreach ($configured as $version => $encoded) {
            if (
                !is_string($encoded)
                || !ctype_digit((string) $version)
                || (int) $version < 1
            ) {
                throw new RuntimeException('The BYOK keyring configuration is invalid.');
            }

            $key = base64_decode($encoded, true);
            if (!is_string($key) || strlen($key) !== 32) {
                throw new RuntimeException('The BYOK keyring configuration is invalid.');
            }

            $keys[(int) $version] = $key;
        }

        if (
            $loadedFromLocalFile
            && $this->localAutoInitialize
            && $this->configuredCurrentVersion < 1
            && $keys !== []
        ) {
            $this->configuredCurrentVersion = max(array_keys($keys));
        }

        $this->keys = $keys;

        return $keys;
    }

    private function readLocalKeyring(): string
    {
        $path = trim($this->keyringFile);
        if ($path === '' || !is_file($path)) {
            return '';
        }

        $encoded = @file_get_contents($path);
        if (!is_string($encoded) || trim($encoded) === '') {
            throw new RuntimeException('The local BYOK keyring cannot be read.');
        }

        return trim($encoded);
    }

    private function initializeLocalKeyring(): string
    {
        $path = trim($this->keyringFile);
        if ($path === '') {
            throw new RuntimeException('The local BYOK keyring path is unavailable.');
        }

        $directory = dirname($path);
        if (
            !is_dir($directory)
            && !@mkdir($directory, 0700, true)
            && !is_dir($directory)
        ) {
            throw new RuntimeException('The local BYOK keyring directory cannot be created.');
        }

        $existing = $this->readLocalKeyring();
        if ($existing !== '') {
            return $existing;
        }

        try {
            $encoded = json_encode(
                [1 => base64_encode(random_bytes(32))],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
            );
        } catch (JsonException $exception) {
            throw new RuntimeException(
                'The local BYOK keyring cannot be initialized.',
                previous: $exception,
            );
        }

        $temporary = @tempnam($directory, 'byok-');
        if (!is_string($temporary)) {
            throw new RuntimeException('The local BYOK keyring cannot be initialized.');
        }

        try {
            if (@file_put_contents($temporary, $encoded, LOCK_EX) === false) {
                throw new RuntimeException('The local BYOK keyring cannot be initialized.');
            }
            @chmod($temporary, 0600);

            if (!@rename($temporary, $path)) {
                $existing = $this->readLocalKeyring();
                if ($existing === '') {
                    throw new RuntimeException('The local BYOK keyring cannot be initialized.');
                }

                return $existing;
            }
            @chmod($path, 0600);
        } finally {
            if (is_file($temporary)) {
                // Created by tempnam() beside the keyring for an atomic rename, never from input.
                // nosemgrep: php.lang.security.unlink-use.unlink-use
                @unlink($temporary);
            }
        }

        return $encoded;
    }
}
