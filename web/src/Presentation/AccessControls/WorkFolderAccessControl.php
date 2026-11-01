<?php

declare(strict_types=1);

namespace Presentation\AccessControls;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessPolicyMode;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use Workspace\Domain\Entities\WorkspaceEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

class WorkFolderAccessControl
{
    public function __construct(private ?AccessDecisionService $access = null)
    {
    }

    public function isGranted(
        Permission $permission,
        UserEntity $user,
        WorkspaceEntity|WorkFolderEntity $subject
    ): bool {
        $capability = match ($permission) {
            Permission::WORK_FOLDER_READ => AccessCapability::READ,
            Permission::WORK_FOLDER_EDIT => AccessCapability::EDIT,
            Permission::WORK_FOLDER_DELETE => AccessCapability::TRASH,
            default => null,
        };

        if ($user->getRole() === Role::ADMIN) {
            if ($subject instanceof WorkFolderEntity && $capability !== null && $this->access !== null) {
                $this->access->isGranted($capability, $user, $subject);
            }
            return true;
        }

        if (
            $subject instanceof WorkFolderEntity
            && $this->access !== null
            && AccessPolicyMode::current() === AccessPolicyMode::ENFORCE
        ) {
            return $capability !== null
                && $this->access->isGranted($capability, $user, $subject);
        }

        $workspace = $subject instanceof WorkFolderEntity
            ? $subject->getWorkspace()
            : $subject;

        $isGranted = match ($permission) {
            Permission::WORK_FOLDER_READ,
            Permission::WORK_FOLDER_EDIT => $this->canRead($user, $workspace),
            Permission::WORK_FOLDER_DELETE => $this->canManage($user, $workspace),
            default => false,
        };
        if ($subject instanceof WorkFolderEntity && $capability !== null) {
            $this->access?->compareLegacyDecision($isGranted, $capability, $user, $subject);
        }

        return $isGranted;
    }

    public function denyUnlessGranted(
        Permission $permission,
        UserEntity $user,
        WorkspaceEntity|WorkFolderEntity $subject
    ): void {
        if (!$this->isGranted($permission, $user, $subject)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
    }

    private function canRead(UserEntity $user, WorkspaceEntity $workspace): bool
    {
        if ($user->getRole() === Role::ADMIN) {
            return true;
        }

        return $workspace->hasUser($user);
    }

    private function canManage(UserEntity $user, WorkspaceEntity $workspace): bool
    {
        if ($user->getRole() === Role::ADMIN) {
            return true;
        }

        return $workspace->getOwner()->getId()->equals($user->getId());
    }
}
