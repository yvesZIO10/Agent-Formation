<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Crypto\Exceptions;

/**
 * The cipher refused to encrypt. In practice this means a broken or unusual
 * OpenSSL build, since the inputs are generated here.
 */
class EncryptionFailedException extends CryptoException
{
}
