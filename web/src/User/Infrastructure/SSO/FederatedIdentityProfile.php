<?php

declare(strict_types=1);

namespace User\Infrastructure\SSO;

final class FederatedIdentityProfile
{
    public function __construct(
        public readonly string $subject,
        public readonly string $email,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly bool $emailVerified,
    ) {
    }
}
