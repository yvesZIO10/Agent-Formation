<?php

declare(strict_types=1);

namespace User\Infrastructure\SSO;

final class OAuthTokenResponse
{
    public function __construct(
        public readonly string $accessToken,
        public readonly ?string $idToken = null,
    ) {
    }
}
