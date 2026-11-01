<?php

declare(strict_types=1);

namespace Workspace\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

final class WorkspaceMembershipRepository implements WorkspaceMembershipRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * A query, not WorkspaceEntity::roleOf(): it runs before the workspace
     * is current, when the memberships collection would load partially and
     * stay so for the rest of the request.
     */
    public function roleOf(WorkspaceEntity $workspace, UserEntity $user): ?WorkspaceMembershipRole
    {
        if ($workspace->getOwner()->getId()->equals($user->getId())) {
            return WorkspaceMembershipRole::OWNER;
        }

        $membership = $this->em->getRepository(WorkspaceMembershipEntity::class)->findOneBy([
            'workspace' => $workspace,
            'user' => $user,
        ]);

        return $membership?->isActive() ? $membership->getRole() : null;
    }
}
