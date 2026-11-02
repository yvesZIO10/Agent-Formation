<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Http\Exceptions;

/**
 * A redirect could not be followed safely: too many of them, a Location that
 * does not parse, or a 301/302 on a request whose method a browser would
 * silently rewrite to GET.
 */
class RedirectRejectedException extends OutboundRequestException
{
}
