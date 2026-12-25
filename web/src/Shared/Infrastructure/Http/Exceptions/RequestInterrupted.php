<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Http\Exceptions;

/** Nobody waits for the answer any more: the creator stopped the work that asked for it (GuardedHttpClient::abandonWhen). */
class RequestInterrupted extends OutboundRequestException
{
    public function __construct()
    {
        parent::__construct('Interrompu à la demande du créateur.');
    }
}
