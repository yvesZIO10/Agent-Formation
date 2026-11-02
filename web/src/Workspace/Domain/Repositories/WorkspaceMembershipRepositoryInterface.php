<?php

declare(strict_types=1);

namespace Workspace\Domain\Repositories;

use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;
use Workspace\Domain\Entities\WorkspaceEntity;

interface WorkspaceMembershipRepositoryInterface
{
    /** Null when the user is not, or no longer, in the workspace. */
    public function roleOf(WorkspaceEntity $workspace, UserEntity $user): ?WorkspaceMembershipRole;
}
