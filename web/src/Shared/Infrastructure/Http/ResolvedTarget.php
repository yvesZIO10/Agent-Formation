<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Http;

/**
 * A destination that has passed {@see AddressGuard}: the host to put in the
 * URL, and the address the connection must be made to.
 *
 * `$host` is the lowercased, IDN-encoded name, or a canonical IP literal.
 * `$ip` is the validated address the connection is pinned to. `$isLiteral`
 * is true when the URL named an IP directly, in which case there is no name
 * to resolve and so nothing to pin.
 */
final class ResolvedTarget
{
    public function __construct(
        public readonly string $host,
        public readonly string $ip,
        public readonly bool $isLiteral,
    ) {
    }
}
