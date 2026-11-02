<?php

declare(strict_types=1);

namespace Presentation\Security;

use Presentation\Jwt\UserJwt;

final readonly class AuthenticationContext
{
    public const COOKIE = 'cookie';
    public const BEARER = 'bearer';
    public const API_KEY = 'api_key';

    public function __construct(
        public string $method,
        public ?UserJwt $session = null,
    ) {
    }
}
