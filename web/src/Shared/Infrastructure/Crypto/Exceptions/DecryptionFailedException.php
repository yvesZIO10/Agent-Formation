<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Crypto\Exceptions;

/**
 * A stored value could not be read back: the envelope was malformed, the
 * authentication tag did not verify, or the key has changed since it was
 * written.
 *
 * Callers are expected to treat this as "these credentials are unreadable,
 * ask the user to re-enter them" rather than as an internal error -- it is a
 * normal consequence of rotating or losing the key.
 */
class DecryptionFailedException extends CryptoException
{
}
