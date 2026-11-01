<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Crypto;

use Override;
use SensitiveParameter;
use Shared\Infrastructure\Crypto\Exceptions\DecryptionFailedException;
use Shared\Infrastructure\Crypto\Exceptions\EncryptionFailedException;

/**
 * AES-256-GCM via ext-openssl.
 *
 * OpenSSL rather than libsodium because these installations run on whatever
 * shared hosting the customer has, and ext-openssl is the one that is always
 * there.
 *
 * The envelope is `v1.{iv}.{tag}.{ciphertext}`, each part base64url without
 * padding. Base64url is chosen so the envelope carries no dot of its own and
 * survives JSON, URLs and form fields untouched. The leading version is what
 * makes a future scheme change possible without a migration: a `v2` reader
 * can still read `v1` rows and rewrite them in place.
 */
final class OpenSslEncrypter implements EncrypterInterface
{
    private const CIPHER = 'aes-256-gcm';

    /** Envelope version. Bump only alongside a reader for the old one. */
    private const VERSION = 'v1';

    /**
     * Key-derivation label. Permanent: changing it silently invalidates every
     * value ever written by this class.
     */
    private const PURPOSE = 'avatawork.encrypter.v1';

    /** GCM's nominal IV length. Never reuse one with the same key. */
    private const IV_LENGTH = 12;

    private const TAG_LENGTH = 16;

    public function __construct(
        private KeyProvider $keys,
    ) {
    }

    #[Override]
    public function isAvailable(): bool
    {
        return $this->keys->has();
    }

    #[Override]
    public function encrypt(
        #[SensitiveParameter]
        string $plaintext,
        string $context = ''
    ): string {
        $key = $this->keys->derive(self::PURPOSE);
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $context,
            self::TAG_LENGTH
        );

        if ($ciphertext === false) {
            // Every input here is generated locally, so this means the cipher
            // itself is unavailable rather than anything about the value.
            throw new EncryptionFailedException(
                'Could not encrypt the value: ' . self::CIPHER
                    . ' is unavailable in this OpenSSL build.'
            );
        }

        return implode('.', [
            self::VERSION,
            self::encode($iv),
            self::encode($tag),
            self::encode($ciphertext),
        ]);
    }

    #[Override]
    public function decrypt(string $ciphertext, string $context = ''): string
    {
        $parts = explode('.', $ciphertext);

        if (count($parts) !== 4) {
            throw new DecryptionFailedException(
                'The stored value is not a recognised encryption envelope.'
            );
        }

        [$version, $iv, $tag, $payload] = $parts;

        if ($version !== self::VERSION) {
            throw new DecryptionFailedException(sprintf(
                'Unsupported encryption envelope version "%s".',
                // Not interpolated raw: this came out of the database and a
                // control character in it should not reach a log verbatim.
                preg_replace('/[^A-Za-z0-9_-]/', '', $version) ?? ''
            ));
        }

        $iv = self::decode($iv);
        $tag = self::decode($tag);
        $payload = self::decode($payload);

        if ($iv === null || $tag === null || $payload === null) {
            throw new DecryptionFailedException(
                'The stored value is corrupt: one of its parts is not valid '
                    . 'base64url.'
            );
        }

        if (strlen($iv) !== self::IV_LENGTH || strlen($tag) !== self::TAG_LENGTH) {
            // Checked before handing anything to OpenSSL: a short tag would
            // otherwise weaken verification rather than fail it.
            throw new DecryptionFailedException(
                'The stored value is corrupt: unexpected nonce or tag length.'
            );
        }

        $plaintext = openssl_decrypt(
            $payload,
            self::CIPHER,
            $this->keys->derive(self::PURPOSE),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $context
        );

        if ($plaintext === false) {
            // Tag mismatch. Indistinguishable by design between a tampered
            // value, the wrong context, and a rotated key -- callers treat all
            // three the same way: ask for the secret again.
            throw new DecryptionFailedException(
                'The stored value could not be decrypted. It was either '
                    . 'written with a different ' . KeyProvider::ENV_NAME
                    . ', or it has been altered.'
            );
        }

        return $plaintext;
    }

    private static function encode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    private static function decode(string $encoded): ?string
    {
        $decoded = base64_decode(
            strtr($encoded, '-_', '+/'),
            true
        );

        return $decoded === false ? null : $decoded;
    }
}
