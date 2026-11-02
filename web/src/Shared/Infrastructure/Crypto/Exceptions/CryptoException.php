<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Crypto\Exceptions;

use RuntimeException;

/**
 * Base for every failure in the encryption layer, so a caller that only needs
 * to know "this value could not be handled" can catch one type.
 */
class CryptoException extends RuntimeException
{
}
