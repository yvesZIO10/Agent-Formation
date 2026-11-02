<?php

declare(strict_types=1);

namespace Presentation\Response\Api\Auth;

use Presentation\Jwt\UserJwt;
use Presentation\Cookies\UserCookie;
use Presentation\Cookies\CsrfCookie;
use Presentation\Response\JsonResponse;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

class AuthResponse extends JsonResponse
{
    public function __construct(UserEntity $user, bool $rememberMe = false)
    {
        $csrfToken = rtrim(strtr(
            base64_encode(random_bytes(32)),
            '+/',
            '-_'
        ), '=');
        $jwt = new UserJwt(
            $user,
            $rememberMe ? UserJwt::TTL_LONG : UserJwt::TTL_SHORT,
            $csrfToken
        );
        $tokenString = $jwt->getJwtString();
        $sessionCookie = new UserCookie($tokenString, $jwt->getExpiresAt());
        $csrfCookie = new CsrfCookie($csrfToken, $jwt->getExpiresAt());

        $data = [
            'authenticated' => true,
            'is_admin' => $user->getRole() === Role::ADMIN,
        ];
        $headers = [
            'Cache-Control' => 'no-store',
            'Set-Cookie' => [
                $sessionCookie->toHeaderValue(),
                $csrfCookie->toHeaderValue(),
            ],
        ];

        parent::__construct(
            $data,
            headers: $headers
        );
    }
}
