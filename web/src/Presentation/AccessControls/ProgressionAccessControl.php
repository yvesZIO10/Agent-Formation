<?php

declare(strict_types=1);

namespace Presentation\AccessControls;

use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use Workspace\Domain\Entities\WorkspaceEntity;

class ProgressionAccessControl
{
    public function isGranted(
        Permission $permission,
        UserEntity $user,
        WorkspaceEntity $workspace
    ): bool {
        return match ($permission) {
            Permission::PROGRESSION_READ,
            Permission::PROGRESSION_EDIT,
            Permission::PROGRESSION_DELETE => $this->canUse($user, $workspace),
            default => false,
        };
    }

    public function denyUnlessGranted(
        Permission $permission,
        UserEntity $user,
        WorkspaceEntity $workspace
    ): void {
        if (!$this->isGranted($permission, $user, $workspace)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
    }

    private function canUse(UserEntity $user, WorkspaceEntity $workspace): bool
    {
        if (!$this->coachEnabled($workspace)) {
            return false;
        }

        if ($user->getRole() === Role::ADMIN) {
            return true;
        }

        return $workspace->hasUser($user);
    }

    private function coachEnabled(WorkspaceEntity $workspace): bool
    {
        return $workspace
            ->getSubscription()
            ?->getPlan()
            ?->getConfig()
            ?->coach
            ?->isEnabled ?? true;
    }
}
