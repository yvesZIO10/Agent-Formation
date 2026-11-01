<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Progression\Domain\Entities\LearningGoalEntity;

class CoachProgramResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private LearningGoalEntity $program
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $program = $this->program;

        return [
            'object' => 'coach_program',
            'id' => $program->getId(),
            'title' => $program->getTitle(),
            'goal_type' => $program->getGoalType()->value,
            'coach_label' => $this->coachLabel($program->getCoachType()->value),
            'frequency' => $program->getFrequency()->value,
            'schedule_time' => $program->getScheduleTime(),
            'schedule_days' => $program->getScheduleDays(),
            'intensity' => $program->getIntensity()->value,
            'allowed_source_types' => $program->getAllowedSourceTypes(),
            'notifications_enabled' => $program->isNotificationsEnabled(),
            'created_at' => new DateTimeResource($program->getCreatedAt()),
            'updated_at' => new DateTimeResource($program->getUpdatedAt()),
        ];
    }

    private function coachLabel(string $coachType): string
    {
        return match ($coachType) {
            'english' => 'English Coach',
            'sales' => 'Sales Coach',
            'project' => 'Project Coach',
            'communication' => 'Communication Coach',
            'productivity' => 'Productivity Coach',
            'leadership' => 'Leadership Coach',
            'customer_success' => 'Customer Success Coach',
            'strategy' => 'Strategy Coach',
            default => 'Skill Coach',
        };
    }
}
