<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\AgentRunEntity;
use Agent\Domain\Entities\WorkstationEntity;
use Agent\Domain\ValueObjects\AgentRunStatus;
use Agent\Domain\ValueObjects\WorkstationStatus;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Revokes a workstation: its next request is refused, its running work ends.
 * By an admin, or because the person it belongs to left the company.
 */
class WorkstationRevocation
{
    public function __construct(
        private EntityManagerInterface $em,
        private SecurityAuditTrail $audit,
    ) {
    }

    public function revoke(WorkstationEntity $workstation, string $actorType, string $actorId): void
    {
        $workstation->revoke();

        $running = $this->em->getRepository(AgentRunEntity::class)->findBy([
            'workstation' => $workstation,
            'status' => AgentRunStatus::RUNNING,
        ]);
        foreach ($running as $run) {
            $run->finish(AgentRunStatus::FAILED);
        }

        $this->audit->recordBestEffort(
            'agent.workstation.revoked',
            'success',
            $actorType,
            $actorId,
            'workstation',
            (string) $workstation->getId(),
            (string) $workstation->getWorkspace()->getId(),
        );
    }

    /** The PCs of a person who leaves the company go with them. */
    public function revokeAllOf(WorkspaceEntity $workspace, UserEntity $user): void
    {
        $workstations = $this->em->getRepository(WorkstationEntity::class)->findBy([
            'workspace' => $workspace,
            'user' => $user,
            'status' => WorkstationStatus::ACTIVE,
        ]);
        foreach ($workstations as $workstation) {
            $this->revoke($workstation, 'membership', (string) $user->getId());
        }
    }
}
