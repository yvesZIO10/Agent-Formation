<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Progression\Domain\Entities\LearningMasterySnapshotEntity;

class LearningMasterySnapshotResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private LearningMasterySnapshotEntity $snapshot
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $snapshot = $this->snapshot;

        return [
            'object' => 'learning_mastery_snapshot',
            'id' => $snapshot->getId(),
            'workspace_id' => $snapshot->getWorkspace()->getId(),
            'user_id' => $snapshot->getUser()->getId(),
            'goal_id' => $snapshot->getGoal()->getId(),
            'target_key' => $snapshot->getTargetKey(),
            'target_label' => $snapshot->getTargetLabel(),
            'mastery_score' => $snapshot->getMasteryScore(),
            'evidence' => $snapshot->getEvidence(),
            'updated_at' => new DateTimeResource($snapshot->getUpdatedAt()),
        ];
    }
}
