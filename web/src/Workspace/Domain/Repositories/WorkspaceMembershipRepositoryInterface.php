<?php

declare(strict_types=1);

namespace Workspace\Domain\Repositories;

use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;

interface WorkspaceMembershipRepositoryInterface
{
    public function add(WorkspaceMembershipEntity $membership): void;
    public function findForWorkspaceAndUser(Id $workspaceId, Id $userId): ?WorkspaceMembershipEntity;
    public function findMicrosoftMembership(
        WorkspaceEntity $workspace,
        UserEntity $user,
        MicrosoftTenantConnectionEntity $connection,
    ): ?WorkspaceMembershipEntity;
}
