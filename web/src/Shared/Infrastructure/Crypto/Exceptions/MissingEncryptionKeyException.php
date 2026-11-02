<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Crypto\Exceptions;

/**
 * The master key is absent from the environment, or is present but malformed.
 *
 * This is deliberately fatal rather than a signal to fall back to plaintext:
 * a secret that silently stops being encrypted is worse than one that refuses
 * to be written at all.
 */
class MissingEncryptionKeyException extends CryptoException
{
}
