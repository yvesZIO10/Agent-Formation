<?php

declare(strict_types=1);

namespace Workspace\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

final class WorkspaceMembershipRepository implements WorkspaceMembershipRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function add(WorkspaceMembershipEntity $membership): void
    {
        $this->em->persist($membership);
    }

    public function findForWorkspaceAndUser(Id $workspaceId, Id $userId): ?WorkspaceMembershipEntity
    {
        return $this->em->getRepository(WorkspaceMembershipEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'user' => $userId,
        ]);
    }

    public function findMicrosoftMembership(
        WorkspaceEntity $workspace,
        UserEntity $user,
        MicrosoftTenantConnectionEntity $connection,
    ): ?WorkspaceMembershipEntity {
        return $this->em->getRepository(WorkspaceMembershipEntity::class)->findOneBy([
            'workspace' => $workspace,
            'user' => $user,
            'tenantConnection' => $connection,
        ]);
    }
}
