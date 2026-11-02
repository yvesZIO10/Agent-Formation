<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Crypto;

use Shared\Infrastructure\Crypto\Exceptions\DecryptionFailedException;
use Shared\Infrastructure\Crypto\Exceptions\EncryptionFailedException;
use Shared\Infrastructure\Crypto\Exceptions\MissingEncryptionKeyException;

/**
 * Authenticated encryption for values that must not be readable from a
 * database dump alone -- third-party OAuth tokens, API keys, and anything
 * else the installation holds on a user's behalf.
 *
 * Every method takes a `$context`, which is bound into the ciphertext as
 * additional authenticated data. It is not secret and is not stored: it is
 * recomputed from the row on the way back in. Binding it means a ciphertext
 * lifted from one row cannot be pasted into another and still decrypt, which
 * an attacker with write access to the database would otherwise be free to
 * do. Pass the same context to {@see decrypt()} that you passed to
 * {@see encrypt()}, or the value will not come back.
 */
interface EncrypterInterface
{
    /**
     * Whether encryption is usable at all, i.e. whether a valid master key is
     * configured.
     *
     * Check this before offering a feature that stores secrets, so the user
     * is told to configure a key rather than meeting an exception.
     */
    public function isAvailable(): bool;

    /**
     * @param string $context Additional authenticated data binding the
     *  ciphertext to where it lives, e.g. "mcp_connection:{$id}:credential".
     *
     * @throws MissingEncryptionKeyException
     * @throws EncryptionFailedException
     */
    public function encrypt(string $plaintext, string $context = ''): string;

    /**
     * @param string $context The same value passed to {@see encrypt()}.
     *
     * @throws MissingEncryptionKeyException
     * @throws DecryptionFailedException When the envelope is malformed, the
     *  tag does not verify, the context differs, or the key has changed.
     */
    public function decrypt(string $ciphertext, string $context = ''): string;
}
