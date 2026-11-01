<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Progression\Application\Services\LearningInteractionContract;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\ValueObjects\LearningActivityStatus;

class LearningActivityResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private LearningActivityEntity $activity,
        private ?LearningActivityAttemptEntity $latestAttempt = null
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $activity = $this->activity;

        return [
            'object' => 'learning_activity',
            'id' => $activity->getId(),
            'workspace_id' => $activity->getWorkspace()->getId(),
            'user_id' => $activity->getUser()->getId(),
            'goal_id' => $activity->getGoal()->getId(),
            'session_id' => $activity->getSession()->getId(),
            'label' => $this->activityLabel($activity->getType()->value),
            'title' => $activity->getTitle(),
            'instruction' => $activity->getInstruction(),
            'answer_mode' => $this->interactionType(),
            'interaction_type' => $this->interactionType(),
            'interaction_payload' => $this->interactionPayload(),
            'evaluation_status' => $this->evaluationStatus(),
            'latest_attempt' => $this->latestAttempt instanceof LearningActivityAttemptEntity
                ? new LearningActivityAttemptResource($this->latestAttempt)
                : null,
            'payload' => $this->publicPayload($activity->getPayload()),
            'position' => $activity->getPosition(),
            'created_at' => new DateTimeResource($activity->getCreatedAt()),
            'updated_at' => new DateTimeResource($activity->getUpdatedAt()),
        ];
    }

    private function interactionType(): string
    {
        $mode = $this->activity->getInteractionMode();

        return LearningInteractionContract::isSupported($mode)
            ? $mode
            : LearningInteractionContract::FREE_TEXT;
    }

    /**
     * @return array<string,mixed>
     */
    private function interactionPayload(): array
    {
        $activity = $this->activity;
        $stored = $activity->getPayload()['interaction_payload'] ?? null;

        if (is_array($stored) && $stored !== []) {
            return $this->translatePlaceholder(
                LearningInteractionContract::ensureVoiceFallback($this->interactionType(), $stored)
            );
        }

        // Legacy activities persisted before the interaction engine: render a
        // deterministic free_text contract derived from the business payload.
        return $this->translatePlaceholder(LearningInteractionContract::derive(
            LearningInteractionContract::FREE_TEXT,
            $activity->getPayload(),
            $activity->getInstruction()
        ) ?? []);
    }

    /**
     * The contract's default placeholder is stored in English; a placeholder
     * the model wrote is not a catalogue entry and comes back unchanged.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function translatePlaceholder(array $payload): array
    {
        if (is_string($payload['placeholder'] ?? null) && $payload['placeholder'] !== '') {
            $payload['placeholder'] = __($payload['placeholder']);
        }

        return $payload;
    }

    private function evaluationStatus(): string
    {
        return match ($this->activity->getStatus()) {
            LearningActivityStatus::COMPLETED => 'validated',
            LearningActivityStatus::NEEDS_REVIEW, LearningActivityStatus::STARTED => 'needs_review',
            default => 'pending',
        };
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function publicPayload(array $payload): array
    {
        unset($payload['evidence_ids'], $payload['interaction_payload']);

        return $payload;
    }

    private function activityLabel(string $type): string
    {
        return match ($type) {
            'diagnostic_probe' => __('Calibration'),
            'micro_lesson' => __('Method'),
            'memory_flashcard' => __('Reflex'),
            'translation_drill', 'roleplay_simulation', 'objection_handling', 'management_feedback' => __('Role-play'),
            'case_study', 'decision_audit', 'prioritization_drill', 'project_triage' => __('Case study'),
            'action_plan_challenge', 'final_assessment' => __('Wrap-up'),
            default => __('Practice'),
        };
    }
}
