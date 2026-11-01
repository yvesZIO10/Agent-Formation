<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Progression\Domain\Entities\LearningGoalEntity;

class LearningGoalResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private LearningGoalEntity $goal
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $goal = $this->goal;

        return [
            'object' => 'learning_goal',
            'id' => $goal->getId(),
            'workspace_id' => $goal->getWorkspace()->getId(),
            'user_id' => $goal->getUser()->getId(),
            'title' => $goal->getTitle(),
            'goal_type' => $goal->getGoalType()->value,
            'coach_type' => $goal->getCoachType()->value,
            'coach_label' => $this->coachLabel($goal->getCoachType()->value),
            'job_title' => $goal->getJobTitle(),
            'responsibilities' => $goal->getResponsibilities(),
            'current_level' => $goal->getCurrentLevel(),
            'desired_outcome' => $goal->getDesiredOutcome(),
            'frequency' => $goal->getFrequency()->value,
            'schedule_time' => $goal->getScheduleTime(),
            'schedule_days' => $goal->getScheduleDays(),
            'intensity' => $goal->getIntensity()->value,
            'allowed_source_types' => $goal->getAllowedSourceTypes(),
            'excluded_project_ids' => $goal->getExcludedProjectIds(),
            'status' => $goal->getStatus()->value,
            'notifications_enabled' => $goal->isNotificationsEnabled(),
            'created_at' => new DateTimeResource($goal->getCreatedAt()),
            'updated_at' => new DateTimeResource($goal->getUpdatedAt()),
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
