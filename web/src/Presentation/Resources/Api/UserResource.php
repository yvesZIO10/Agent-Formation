<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Application;
use Exception;
use JsonSerializable;
use Presentation\Resources\CountryResource;
use Presentation\Resources\DateTimeResource;
use User\Domain\Entities\UserEntity;

class UserResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private UserEntity $user,
        private array $extend = []
    ) {
    }

    public function jsonSerialize(): array
    {
        $u = $this->user;

        $first = trim($u->getFirstName()->value);
        $last = trim($u->getLastName()->value);

        // Safe by default. Account-only fields must be opted into explicitly
        // by a handler that is serializing the authenticated user themself.
        $data = [
            'id' => $u->getId(),
            'first_name' => $u->getFirstName(),
            'last_name' => $u->getLastName(),
            'name' => trim($first . ' ' . $last),
            'avatar' => "https://www.gravatar.com/avatar/"
                . md5((string) $u->getId()) . "?d=blank",
        ];

        if (!in_array('private', $this->extend, true)) {
            return $data;
        }

        $cap = $u->getWorkspaceCap()->value;

        if ($cap === 0) {
            $cap = Application::make('option.site.workspace_cap', null);

            if (is_string($cap) && $cap == '') {
                $cap = null;
            }
        }

        $data += [
            'role' => $u->getRole()->value == 1 ? 'admin' : 'user',
            'email' => $u->getEmail(),
            'language' => $u->getLanguage(),
            'has_password' => $u->hasPassword(),

            // Calculated amount of workspaces user can have
            'workspace_cap' => $cap,

            'created_at' => new DateTimeResource($u->getCreatedAt()),
            'updated_at' => new DateTimeResource($u->getUpdatedAt()),
            'country' => $u->getCountryCode()
                ? new CountryResource($u->getCountryCode()->value) : null,
            'city_name' => $u->getCityName(),
            'is_email_verified' => $u->isEmailVerified(),
            'workspace' => $u->getCurrentWorkspace() === null
                ? null
                : new WorkspaceResource($u->getCurrentWorkspace(), ['private']),
        ];

        if (in_array('profile', $this->extend, true)) {
            $data['phone_number'] = $u->getPhoneNumber();
        }

        if (in_array('api_key', $this->extend, true)) {
            $data['api_key'] = $u->getApiKey();
        }

        if (in_array('affiliate', $this->extend, true)) {
            $data['affiliate'] = new AffiliateResource($u->getAffiliate());
        }

        if (in_array('preferences', $this->extend, true)) {
            $data['preferences'] = $u->getPreferences();
        }

        // The authenticated user may resolve their own Gravatar.
        $data['avatar'] = "https://www.gravatar.com/avatar/"
            . md5((string) $u->getId()) . "?d=blank";

        if (in_array('workspace', $this->extend, true)) {
            $data['workspaces'] = $this->getWorkspaces();
            $data['owned_workspaces'] = $this->getOwnedWorkspaces();
        }

        return $data;
    }

    /**
     * @return array
     * @throws Exception
     */
    private function getWorkspaces(): array
    {
        $workspaces = [];

        foreach ($this->user->getWorkspaces() as $wu) {
            $workspaces[] = new WorkspaceResource($wu);
        }

        return $workspaces;
    }

    private function getOwnedWorkspaces(): array
    {
        $workspaces = [];

        foreach ($this->user->getOwnedWorkspaces() as $wu) {
            $workspaces[] = new WorkspaceResource($wu);
        }

        return $workspaces;
    }
}
