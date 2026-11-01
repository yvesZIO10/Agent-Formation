<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use WorkFolder\Domain\Entities\WorkFolderWorkEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderWorkPriority;
use WorkFolder\Domain\ValueObjects\WorkFolderWorkState;

class WorkFolderWorkResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private WorkFolderWorkEntity $work
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $work = $this->work;
        $artifact = $work->getArtifactItem();

        return [
            'object' => 'work_folder_work',
            'id' => $work->getId(),
            'folder_id' => $work->getFolder()->getId(),
            'title' => $work->getTitle(),
            'description' => $work->getDescription(),
            'state' => $work->getState()->value,
            'state_label' => $this->stateLabel($work->getState()),
            'priority' => $work->getPriority()->value,
            'priority_label' => $this->priorityLabel($work->getPriority()),
            'due_at' => new DateTimeResource($work->getDueAt()),
            'starts_at' => new DateTimeResource($work->getStartsAt()),
            'ends_at' => new DateTimeResource($work->getEndsAt()),
            'artifact_item' => $artifact ? [
                'id' => (string) $artifact->getId(),
                'title' => $artifact->getTitle(),
                'type' => $artifact->getType()->value,
            ] : null,
            'created_at' => new DateTimeResource($work->getCreatedAt()),
            'updated_at' => new DateTimeResource($work->getUpdatedAt()),
            'user' => $work->getUser() ? new UserResource($work->getUser()) : null,
        ];
    }

    private function stateLabel(WorkFolderWorkState $state): string
    {
        return match ($state) {
            WorkFolderWorkState::TODO => p__('input-value', 'To do'),
            WorkFolderWorkState::IN_PROGRESS => p__('input-value', 'In progress'),
            WorkFolderWorkState::WAITING => p__('input-value', 'Pending'),
            WorkFolderWorkState::DONE => p__('input-value', 'Completed'),
            WorkFolderWorkState::CANCELLED => p__('input-value', 'Dropped'),
        };
    }

    private function priorityLabel(WorkFolderWorkPriority $priority): string
    {
        return match ($priority) {
            WorkFolderWorkPriority::LOW => p__('input-value', 'Minor'),
            WorkFolderWorkPriority::NORMAL => p__('input-value', 'Normal'),
            WorkFolderWorkPriority::HIGH => p__('input-value', 'Major'),
            WorkFolderWorkPriority::URGENT => p__('input-value', 'Urgent'),
        };
    }
}
