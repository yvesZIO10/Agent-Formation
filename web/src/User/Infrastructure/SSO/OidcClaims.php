<?php

declare(strict_types=1);

namespace User\Infrastructure\SSO;

final class OidcClaims
{
    public function __construct(
        public readonly string $subject,
        public readonly object $claims,
    ) {
    }
}
