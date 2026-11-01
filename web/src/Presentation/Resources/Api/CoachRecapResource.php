<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Progression\Application\Services\AttemptPublicationPolicy;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningMasterySnapshotEntity;
use Progression\Domain\Entities\LearningMemoryCardEntity;
use Progression\Domain\ValueObjects\LearningEvaluationVerdict;

class CoachRecapResource implements JsonSerializable
{
    use Traits\TwigResource;

    /**
     * @param iterable<LearningActivityEntity> $activities
     * @param iterable<LearningActivityAttemptEntity> $attempts
     * @param iterable<LearningMasterySnapshotEntity> $snapshots
     * @param iterable<LearningMemoryCardEntity> $cardsAdded
     */
    public function __construct(
        private CoachSessionEntity $session,
        private iterable $activities,
        private iterable $attempts,
        private iterable $snapshots,
        private iterable $cardsAdded
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $attemptsByActivity = [];
        foreach ($this->attempts as $attempt) {
            $activityId = (string) $attempt->getActivity()->getId();
            if (!isset($attemptsByActivity[$activityId])) {
                $attemptsByActivity[$activityId] = $attempt;
            }
        }

        $activitiesWithAttempts = [];
        foreach ($this->activities as $activity) {
            $activityId = (string) $activity->getId();
            $attempt = $attemptsByActivity[$activityId] ?? null;
            $activitiesWithAttempts[] = [
                'activity' => new LearningActivityResource($activity),
                'attempt' => $attempt ? new LearningActivityAttemptResource($attempt) : null,
            ];
        }

        $snapshotList = [];
        foreach ($this->snapshots as $snapshot) {
            $snapshotList[] = new LearningMasterySnapshotResource($snapshot);
        }

        $cardsList = [];
        foreach ($this->cardsAdded as $card) {
            $cardsList[] = new LearningMemoryCardResource($card);
        }

        return [
            'object' => 'coach_recap',
            'session' => new CoachSessionResource($this->session),
            'activities_with_attempts' => $activitiesWithAttempts,
            'snapshots' => $snapshotList,
            'cards_added' => $cardsList,
            'user_citations' => $this->extractCitations($attemptsByActivity),
        ];
    }

    /**
     * @param array<string, LearningActivityAttemptEntity> $attemptsByActivity
     * @return list<string>
     */
    private function extractCitations(array $attemptsByActivity): array
    {
        $citations = [];
        $policy = new AttemptPublicationPolicy();
        foreach ($attemptsByActivity as $attempt) {
            if (!$policy->isPublishable($attempt)) {
                continue;
            }

            if ($attempt->getVerdict() !== LearningEvaluationVerdict::PASS) {
                continue;
            }

            $evaluation = $attempt->getEvaluationJson();
            $corrected = $evaluation['corrected_answer'] ?? null;
            if (is_string($corrected) && trim($corrected) !== '') {
                $citations[] = trim($corrected);
            }
        }

        return array_values(array_unique($citations));
    }
}
