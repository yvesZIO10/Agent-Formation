<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Services\LibraryItemReadPolicy;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskPriority;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;

class WorkFolderTaskResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private WorkFolderTaskEntity $task,
        private ?UserEntity $viewer = null,
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $task = $this->task;
        $document = $task->getDocument();
        $documentIsReadable = $this->viewer !== null
            && (new LibraryItemReadPolicy())->isGranted(
                $this->viewer,
                $document,
                $task->getFolder()->getWorkspace()
            );

        return [
            'object' => 'work_folder_task',
            'id' => $task->getId(),
            'folder_id' => $task->getFolder()->getId(),
            'folder_name' => $task->getFolder()->getName(),
            'document_id' => $documentIsReadable ? $document->getId() : null,
            'document_href' => $documentIsReadable
                ? '/app/editor/' . (string) $document->getId()
                : null,
            'title' => $task->getTitle(),
            'description' => $task->getDescription(),
            'status' => $task->getStatus()->value,
            'status_label' => $this->statusLabel($task->getStatus()),
            'priority' => $task->getPriority()->value,
            'priority_label' => $this->priorityLabel($task->getPriority()),
            'due_at' => new DateTimeResource($task->getDueAt()),
            'remind_at' => new DateTimeResource($task->getRemindAt()),
            'completed_at' => new DateTimeResource($task->getCompletedAt()),
            'sort_order' => $task->getSortOrder(),
            'metadata' => $task->getMetadata(),
            'created_at' => new DateTimeResource($task->getCreatedAt()),
            'updated_at' => new DateTimeResource($task->getUpdatedAt()),
            'user' => $task->getUser() ? new UserResource($task->getUser()) : null,
            'assignee' => $task->getAssignee() ? new UserResource($task->getAssignee()) : null,
        ];
    }

    private function statusLabel(WorkFolderTaskStatus $status): string
    {
        return match ($status) {
            WorkFolderTaskStatus::TODO => p__('input-value', 'To do'),
            WorkFolderTaskStatus::IN_PROGRESS => p__('input-value', 'In progress'),
            WorkFolderTaskStatus::WAITING => p__('input-value', 'Pending'),
            WorkFolderTaskStatus::DONE => p__('input-value', 'Done'),
            WorkFolderTaskStatus::CANCELLED => p__('input-value', 'Canceled'),
        };
    }

    private function priorityLabel(WorkFolderTaskPriority $priority): string
    {
        return match ($priority) {
            WorkFolderTaskPriority::LOW => p__('input-value', 'Minor'),
            WorkFolderTaskPriority::NORMAL => p__('input-value', 'Normal'),
            WorkFolderTaskPriority::HIGH => p__('input-value', 'Major'),
            WorkFolderTaskPriority::URGENT => p__('input-value', 'Urgent'),
        };
    }
}
