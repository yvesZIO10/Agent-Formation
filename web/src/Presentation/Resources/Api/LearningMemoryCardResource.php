<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Progression\Domain\Entities\LearningMemoryCardEntity;

class LearningMemoryCardResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private LearningMemoryCardEntity $card
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $card = $this->card;

        return [
            'object' => 'learning_memory_card',
            'id' => $card->getId(),
            'workspace_id' => $card->getWorkspace()->getId(),
            'user_id' => $card->getUser()->getId(),
            'goal_id' => $card->getGoal()->getId(),
            'source_session_id' => $card->getSourceSession()?->getId(),
            'source_activity_id' => $card->getSourceActivity()?->getId(),
            'front' => $card->getFront(),
            'back' => $card->getBack(),
            'context' => $card->getContext(),
            'difficulty' => $card->getDifficulty(),
            'mastery_score' => $card->getMasteryScore(),
            'next_review_at' => new DateTimeResource($card->getNextReviewAt()),
            'last_reviewed_at' => new DateTimeResource($card->getLastReviewedAt()),
            'created_at' => new DateTimeResource($card->getCreatedAt()),
            'updated_at' => new DateTimeResource($card->getUpdatedAt()),
        ];
    }
}
