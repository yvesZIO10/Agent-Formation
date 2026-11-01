<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Progression\Application\Services\AttemptPublicationPolicy;
use Progression\Domain\Entities\LearningActivityAttemptEntity;

class LearningActivityAttemptResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private LearningActivityAttemptEntity $attempt
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $attempt = $this->attempt;
        $policy = new AttemptPublicationPolicy();
        $isPublishable = $policy->isPublishable($attempt);

        return [
            'object' => 'learning_activity_attempt',
            'id' => $attempt->getId(),
            'workspace_id' => $attempt->getWorkspace()->getId(),
            'user_id' => $attempt->getUser()->getId(),
            'goal_id' => $attempt->getGoal()->getId(),
            'session_id' => $attempt->getSession()->getId(),
            'activity_id' => $attempt->getActivity()->getId(),
            'answer_text' => $attempt->getAnswerText(),
            'answer_json' => $attempt->getAnswerJson(),
            'evaluation_status' => $policy->status($attempt),
            'evaluation' => $policy->publicEvaluation($attempt),
            'score' => $isPublishable ? $attempt->getScore() : null,
            'verdict' => $isPublishable ? $attempt->getVerdict()?->value : null,
            'created_at' => new DateTimeResource($attempt->getCreatedAt()),
        ];
    }
}
