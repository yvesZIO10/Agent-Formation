<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Http\Exceptions;

/**
 * The destination is not one the server should be fetching on a user's
 * behalf: a private, loopback or reserved address, a name that does not
 * resolve, an unsupported scheme, or a malformed address.
 *
 * A private address and an unresolvable name produce the same message on
 * purpose. Telling them apart would let anyone who can submit a URL use the
 * server's resolver to learn which internal hostnames exist. The precise
 * cause is kept in {@see getReason()} for logs.
 */
class BlockedAddressException extends OutboundRequestException
{
    public function __construct(
        string $message,
        private readonly string $reason,
    ) {
        parent::__construct($message);
    }

    /**
     * The precise cause, for logs only. May name internal addresses: never
     * show it to a user or hand it to a model.
     */
    public function getReason(): string
    {
        return $this->reason;
    }
}
