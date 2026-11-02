<?php

declare(strict_types=1);

namespace User\Infrastructure\SSO;

interface OidcTokenVerifierInterface
{
    public function verify(
        string $provider,
        string $idToken,
        string $clientId,
        string $expectedNonce,
    ): OidcClaims;
}
