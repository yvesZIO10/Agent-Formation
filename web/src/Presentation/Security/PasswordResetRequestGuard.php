<?php

declare(strict_types=1);

namespace Presentation\Security;

use Presentation\Cookies\PasswordRecoveryCookieManager;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Owns the browser-bound inputs accepted by the password-reset endpoint.
 */
final class PasswordResetRequestGuard
{
    public function __construct(
        private Validator $validator,
        private PasswordRecoveryCookieManager $cookies,
        private SameOriginPolicy $sameOrigin,
    ) {
    }

    public function isSameOrigin(ServerRequestInterface $request): bool
    {
        return $this->sameOrigin->allows($request);
    }

    public function recoveryToken(
        ServerRequestInterface $request,
        string $userId,
    ): ?string {
        return $this->cookies->valueFromRequest($request, $userId);
    }

    public function validatedPassword(ServerRequestInterface $request): string
    {
        $this->validator->validateRequest($request, [
            // Not a common password: the shared policy (C2-03).
            'password' => 'required|string|min:8|max:128'
                . '|regex:/\A[^\x00]*\z/D|uncommon_password',
        ]);

        $payload = (object) $request->getParsedBody();

        return (string) $payload->password;
    }
}
