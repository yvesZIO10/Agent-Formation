<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Crypto;

use SensitiveParameter;
use Shared\Infrastructure\Crypto\Exceptions\MissingEncryptionKeyException;

/**
 * Holds the installation's master encryption key and derives per-purpose
 * subkeys from it.
 *
 * The key lives in .env rather than in the `option` table for the obvious
 * reason: the option table is in the database, and a database dump that also
 * contained the key would encrypt nothing in practice. It also has to be
 * readable before Doctrine is.
 *
 * Nothing encrypts with the master key directly. Every consumer asks for a
 * subkey by purpose, so two subsystems sharing one installation key never
 * share key material, and a ciphertext from one can never be decrypted by the
 * other.
 */
final class KeyProvider
{
    /** The environment variable the master key is read from. */
    public const ENV_NAME = 'APP_ENCRYPTION_KEY';

    /**
     * Marks a base64-encoded key. Without it there is no way to tell a raw
     * 32-byte key from a base64 string that happens to be 32 characters long.
     */
    public const ENCODED_PREFIX = 'base64:';

    /** Length of the master key and of every derived subkey, in bytes. */
    public const KEY_LENGTH = 32;

    private readonly ?string $raw;

    /** @var array<string,string> Derived subkeys, by purpose. */
    private array $derived = [];

    public function __construct(
        #[SensitiveParameter]
        ?string $key = null,
    ) {
        // Read from the environment when nothing is injected, so the container
        // can construct this with no configuration while tests can pass a key
        // directly.
        $this->raw = $key ?? env(self::ENV_NAME);
    }

    /**
     * Whether a usable key is configured.
     *
     * Callers use this to render a "set up encryption" banner or to refuse a
     * write cleanly, instead of catching an exception from {@see master()}.
     */
    public function has(): bool
    {
        try {
            $this->master();
            return true;
        } catch (MissingEncryptionKeyException) {
            return false;
        }
    }

    /**
     * Derive a subkey for one purpose.
     *
     * @param string $purpose A stable, namespaced label, e.g.
     *  "avatawork.encrypter.v1". Changing it changes the key, which makes every
     *  value encrypted under the old label unreadable -- so treat these as
     *  permanent once anything has been written with them.
     *
     * @throws MissingEncryptionKeyException
     */
    public function derive(string $purpose): string
    {
        if ($purpose === '') {
            throw new MissingEncryptionKeyException(
                'A key purpose is required; deriving from an empty purpose '
                    . 'would hand every subsystem the same key.'
            );
        }

        return $this->derived[$purpose] ??= hash_hkdf(
            'sha256',
            $this->master(),
            self::KEY_LENGTH,
            $purpose
        );
    }

    /**
     * Generate a new master key, in the form it should be written to .env.
     *
     * Used by the installer and by the console command that retrofits an
     * existing installation.
     */
    public static function generate(): string
    {
        return self::ENCODED_PREFIX . base64_encode(
            random_bytes(self::KEY_LENGTH)
        );
    }

    /**
     * The raw master key bytes.
     *
     * @throws MissingEncryptionKeyException
     */
    private function master(): string
    {
        $raw = $this->raw;

        if ($raw === null || trim($raw) === '') {
            throw new MissingEncryptionKeyException(sprintf(
                '%s is not set. Generate one with `php bin/console '
                    . 'app:generate-key` and add it to .env.',
                self::ENV_NAME
            ));
        }

        $raw = trim($raw);

        if (str_starts_with($raw, self::ENCODED_PREFIX)) {
            $decoded = base64_decode(
                substr($raw, strlen(self::ENCODED_PREFIX)),
                true
            );

            if ($decoded === false) {
                throw new MissingEncryptionKeyException(sprintf(
                    '%s is marked base64 but could not be decoded.',
                    self::ENV_NAME
                ));
            }
        } else {
            // Tolerate a raw key so an operator who wrote one by hand is not
            // locked out, but it still has to be the right length.
            $decoded = $raw;
        }

        if (strlen($decoded) !== self::KEY_LENGTH) {
            throw new MissingEncryptionKeyException(sprintf(
                '%s must be %d bytes, got %d. Generate a valid one with '
                    . '`php bin/console app:generate-key`.',
                self::ENV_NAME,
                self::KEY_LENGTH,
                strlen($decoded)
            ));
        }

        return $decoded;
    }
}
