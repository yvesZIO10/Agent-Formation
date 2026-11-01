<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Http\Exceptions;

use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;

/**
 * Base for every refusal by the guarded HTTP client.
 *
 * Implements the PSR-18 exception interface, so code that already catches
 * ClientExceptionInterface around a request handles these without change.
 *
 * Messages are written to be shown to the person who supplied the URL -- and
 * through tool results, to the model -- so they never carry a resolved IP
 * address or other detail about the network the server sits on.
 */
class OutboundRequestException extends RuntimeException implements
    ClientExceptionInterface
{
}
