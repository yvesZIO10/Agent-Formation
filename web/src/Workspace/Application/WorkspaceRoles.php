<?php

declare(strict_types=1);

namespace Workspace\Application;

use AgentWork\Domain\MissionException;
use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Repositories\MicrosoftGroupRoleBindingRepositoryInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipOrigin;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * A member's role in the workspace (trou n°5). Without a recorded role a
 * member is an editor. The owner changes it; a role that comes from a
 * Microsoft group is changed in Microsoft.
 */
final class WorkspaceRoles
{
    public function __construct(
        private WorkspaceMembershipRepositoryInterface $memberships,
        private EntityManagerInterface $entityManager,
        private ?MicrosoftGroupRoleBindingRepositoryInterface $bindings = null,
    ) {
    }

    /** @return array{role:string,from_microsoft:bool} */
    public function roleOf(WorkspaceEntity $workspace, UserEntity $member): array
    {
        $membership = $this->memberships->findForWorkspaceAndUser($workspace->getId(), $member->getId());

        return [
            'role' => ($membership?->getRole() ?? WorkspaceMembershipRole::EDITOR)->value,
            'from_microsoft' => $this->managedByMicrosoft($workspace, $membership),
        ];
    }

    /**
     * A role is Microsoft's only while its connection is active and still binds a group in this
     * workspace. Cut or unbound, the role was stuck and greyed out for good (27/10).
     */
    private function managedByMicrosoft(WorkspaceEntity $workspace, ?WorkspaceMembershipEntity $membership): bool
    {
        if ($membership?->getOrigin() !== WorkspaceMembershipOrigin::MICROSOFT) {
            return false;
        }
        $connection = $membership->getTenantConnection();
        if ($connection === null || !$connection->isActive()) {
            return false;
        }
        // Without the bindings to look at, Microsoft keeps it, as before.
        $bound = $this->bindings?->forWorkspaceConnection($workspace->getId(), $connection) ?? [true];

        return (is_array($bound) ? $bound : iterator_to_array($bound, false)) !== [];
    }

    public function set(WorkspaceEntity $workspace, UserEntity $owner, string $userId, string $role): void
    {
        if (!$workspace->getOwner()->getId()->equals($owner->getId())) {
            throw new MissionException('workspace_owner_required', 403);
        }
        $value = match ($role) {
            'viewer' => WorkspaceMembershipRole::VIEWER,
            'editor' => WorkspaceMembershipRole::EDITOR,
            'manager' => WorkspaceMembershipRole::MANAGER,
            default => null,
        };
        $member = null;
        foreach ($workspace->getUsers() as $user) {
            if ((string) $user->getId() === $userId) {
                $member = $user;
            }
        }
        if ($value === null || $member === null) {
            throw new MissionException('invalid_role', 422);
        }
        $membership = $this->memberships->findForWorkspaceAndUser($workspace->getId(), $member->getId());
        if ($this->managedByMicrosoft($workspace, $membership)) {
            throw new MissionException('role_managed_by_microsoft', 409);
        }
        $membership?->releaseFromMicrosoft();
        if ($membership === null) {
            $this->memberships->add(new WorkspaceMembershipEntity($workspace, $member, $value));
        }
        $membership?->synchronizeRole($value);
        $this->entityManager->flush();
    }
}
