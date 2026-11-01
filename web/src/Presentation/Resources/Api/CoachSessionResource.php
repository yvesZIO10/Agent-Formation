<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningMemoryCardEntity;

class CoachSessionResource implements JsonSerializable
{
    use Traits\TwigResource;

    /**
     * @param iterable<LearningActivityEntity> $activities
     * @param iterable<LearningMemoryCardEntity> $memoryCards
     */
    public function __construct(
        private CoachSessionEntity $session,
        private iterable $activities = [],
        private iterable $memoryCards = []
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $session = $this->session;
        $activities = [];
        foreach ($this->activities as $activity) {
            $activities[] = new LearningActivityResource($activity);
        }

        $memoryCards = [];
        foreach ($this->memoryCards as $card) {
            $memoryCards[] = new LearningMemoryCardResource($card);
        }

        return [
            'object' => 'coach_session',
            'id' => $session->getId(),
            'workspace_id' => $session->getWorkspace()->getId(),
            'user_id' => $session->getUser()->getId(),
            'goal_id' => $session->getGoal()->getId(),
            'title' => $session->getTitle(),
            'source_period_start' => new DateTimeResource($session->getSourcePeriodStart()),
            'source_period_end' => new DateTimeResource($session->getSourcePeriodEnd()),
            'content' => $this->publicContent($session->getContent()),
            'generated_at' => new DateTimeResource($session->getGeneratedAt()),
            'started_at' => new DateTimeResource($session->getStartedAt()),
            'completed_at' => new DateTimeResource($session->getCompletedAt()),
            'created_at' => new DateTimeResource($session->getCreatedAt()),
            'updated_at' => new DateTimeResource($session->getUpdatedAt()),
            'activities' => $activities,
            'memory_cards' => $memoryCards,
        ];
    }

    /**
     * @param array<string,mixed> $content
     * @return array<string,mixed>
     */
    private function publicContent(array $content): array
    {
        unset(
            $content['prompt_payload'],
            $content['content_source'],
            $content['quality_status'],
            $content['fallback_reason'],
            $content['quality_metrics'],
            $content['evidence'],
            $content['evidence_ids'],
            $content['activities'],
            $content['memory_seed']
        );

        return $content;
    }
}
