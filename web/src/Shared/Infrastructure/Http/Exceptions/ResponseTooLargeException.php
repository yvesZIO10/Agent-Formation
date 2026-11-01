<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Http\Exceptions;

/**
 * The response body went past the client's size limit. The transfer is
 * aborted at that point rather than read to the end and discarded.
 */
class ResponseTooLargeException extends OutboundRequestException
{
}
