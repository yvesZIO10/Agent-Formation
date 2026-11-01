<?php

declare(strict_types=1);

namespace Presentation\Resources\Shell;

use Application;
use JsonSerializable;
use User\Domain\Entities\UserEntity;

final readonly class UserShellResource implements JsonSerializable
{
    public function __construct(private UserEntity $user)
    {
    }

    public function jsonSerialize(): array
    {
        $cap = $this->user->getWorkspaceCap()->value;
        if ($cap === 0) {
            $configured = Application::make('option.site.workspace_cap', null);
            $cap = is_numeric($configured) ? (int) $configured : null;
        }

        $first = trim($this->user->getFirstName()->value);
        $last = trim($this->user->getLastName()->value);

        return [
            'id' => $this->user->getId(),
            'first_name' => $this->user->getFirstName(),
            'last_name' => $this->user->getLastName(),
            'name' => trim($first . ' ' . $last),
            'email' => $this->user->getEmail(),
            'avatar' => 'https://www.gravatar.com/avatar/'
                . md5((string) $this->user->getId()) . '?d=blank',
            'role' => $this->user->getRole()->value === 1 ? 'admin' : 'user',
            'language' => $this->user->getLanguage(),
            'is_email_verified' => $this->user->isEmailVerified(),
            'preferences' => $this->user->getPreferences(),
            'workspace_cap' => $cap,
        ];
    }
}
