<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\ForbiddenActionsEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Doctrine\ORM\EntityManagerInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The list that applies to one software: the company's, or else the brief's.
 * The company is named, not taken from the scope: the agent API runs outside it.
 */
class ForbiddenActions
{
    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    /** @return list<string> */
    public function of(WorkspaceEntity $workspace, TrainingSoftware $software): array
    {
        return $this->row($workspace, $software)?->getActions() ?? ForbiddenActionsEntity::DEFAULTS;
    }

    public function row(WorkspaceEntity $workspace, TrainingSoftware $software): ?ForbiddenActionsEntity
    {
        return $this->em->getRepository(ForbiddenActionsEntity::class)->findOneBy(['workspace' => $workspace, 'software' => $software]);
    }
}
