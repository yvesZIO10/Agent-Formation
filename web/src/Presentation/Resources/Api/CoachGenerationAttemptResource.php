<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Progression\Domain\Entities\CoachGenerationAttemptEntity;

class CoachGenerationAttemptResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private CoachGenerationAttemptEntity $attempt
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $attempt = $this->attempt;

        return [
            'object' => 'coach_generation',
            'id' => $attempt->getId(),
            'status' => $attempt->getStatus()->value,
            'reason' => $attempt->getReason()?->value,
            'trigger' => $attempt->getTrigger()->value,
            'session_id' => $attempt->getSession()?->getId(),
            'source_count' => $attempt->getSourceCount(),
            'source_type_counts' => $attempt->getSourceTypeCounts(),
            'context_status' => $attempt->getContextStatus(),
            'evidence_count' => $attempt->getEvidenceCount(),
            'evidence_type_counts' => $attempt->getEvidenceTypeCounts(),
            'planner_retry_count' => $attempt->getPlannerRetryCount(),
            'session_retry_count' => $attempt->getSessionRetryCount(),
            'retry_count' => [
                'planner' => $attempt->getPlannerRetryCount(),
                'session' => $attempt->getSessionRetryCount(),
            ],
            'last_stage' => $attempt->getLastStage(),
            'quality_rejection_code' => $attempt->getQualityRejectionCode(),
            'failure_code' => $attempt->getQualityRejectionCode() ?? $attempt->getReason()?->value,
            'next_action' => $this->nextAction(),
            'created_at' => new DateTimeResource($attempt->getCreatedAt()),
            'started_at' => new DateTimeResource($attempt->getStartedAt()),
            'finished_at' => new DateTimeResource($attempt->getFinishedAt()),
        ];
    }

    private function nextAction(): ?string
    {
        return match ($this->attempt->getReason()?->value) {
            'insufficient_sources' => 'add_documents',
            'quality_rejected' => 'open_work_folders',
            'provider_unavailable', 'unexpected_error' => 'retry',
            default => null,
        };
    }
}
