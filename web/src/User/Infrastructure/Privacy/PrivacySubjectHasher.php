<?php

declare(strict_types=1);

namespace User\Infrastructure\Privacy;

use Easy\Container\Attributes\Inject;
use User\Domain\Entities\UserEntity;

final class PrivacySubjectHasher
{
    public function __construct(
        #[Inject('config.security.rate_limit_hmac_key')]
        private string $key = '',
    ) {
    }

    public function forUser(UserEntity $user): string
    {
        return $this->forBytes(
            $user->getId()->getValue()->getBytes()
        );
    }

    public function forBytes(string $userId): string
    {
        if ($this->key === '') {
            throw new \RuntimeException(
                'Privacy subject hashing is not configured.'
            );
        }

        return hash_hmac(
            'sha256',
            "avatawork-privacy-subject-v1\0" . $userId,
            $this->key
        );
    }
}
