<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;

class WorkFolderItemResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private WorkFolderItemEntity $item
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $item = $this->item;

        return [
            'object' => 'work_folder_item',
            'id' => $item->getId(),
            'folder_id' => $item->getFolder()->getId(),
            'type' => $item->getType()->value,
            'type_label' => $this->typeLabel($item->getType()),
            'title' => $item->getTitle(),
            'body' => $item->getBody(),
            'is_done' => $item->isDone(),
            'due_at' => new DateTimeResource($item->getDueAt()),
            'metadata' => $item->getMetadata() ?? [],
            'created_at' => new DateTimeResource($item->getCreatedAt()),
            'updated_at' => new DateTimeResource($item->getUpdatedAt()),
            'user' => $item->getUser() ? new UserResource($item->getUser()) : null,
        ];
    }

    private function typeLabel(WorkFolderItemType $type): string
    {
        return match ($type) {
            WorkFolderItemType::NOTE => p__('input-value', 'Note'),
            WorkFolderItemType::TASK => p__('input-value', 'Old task'),
            WorkFolderItemType::ARTIFACT => p__('input-value', 'AI output'),
        };
    }
}
