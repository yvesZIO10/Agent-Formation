<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use User\Domain\Entities\UserEntity;

/**
 * Deliberately minimal representation of another user.
 *
 * Never replace this resource with UserResource in shared or public payloads:
 * UserResource may contain account-only information when explicitly extended.
 */
final class AuthorResource implements JsonSerializable
{
    public function __construct(private UserEntity $user)
    {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $first = trim($this->user->getFirstName()->value);
        $last = trim($this->user->getLastName()->value);

        return [
            'id' => (string) $this->user->getId(),
            'name' => trim($first . ' ' . $last),
            'avatar' => 'https://www.gravatar.com/avatar/'
                . md5((string) $this->user->getId()) . '?d=blank',
        ];
    }
}
