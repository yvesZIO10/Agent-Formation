<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;

class WorkFolderLinkResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private WorkFolderLinkEntity $link,
        private ?array $resolved = null
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $link = $this->link;
        $isAvailable = ($this->resolved['is_available'] ?? true) === true;

        return [
            'object' => 'work_folder_link',
            'id' => $link->getId(),
            'folder_id' => $link->getFolder()->getId(),
            'task_id' => $link->getTask()?->getId(),
            'type' => $link->getType()->value,
            'type_label' => $this->typeLabel($link->getType()),
            'share_mode' => $link->getShareMode()->value,
            'resource_id' => $isAvailable ? $link->getResourceId() : null,
            'title' => $isAvailable ? $link->getTitle() : null,
            'href' => $this->resolved['href'] ?? null,
            'is_available' => $this->resolved['is_available'] ?? true,
            'resolved_title' => $this->resolved['title'] ?? null,
            'resolved_object' => $this->resolved['object'] ?? null,
            'resolved_description' => $this->resolved['description'] ?? null,
            'unavailable_reason' => $this->resolved['unavailable_reason'] ?? null,
            'metadata' => $isAvailable ? ($link->getMetadata() ?? []) : [],
            'created_at' => new DateTimeResource($link->getCreatedAt()),
            'updated_at' => new DateTimeResource($link->getUpdatedAt()),
            'user' => $link->getUser() ? new UserResource($link->getUser()) : null,
        ];
    }

    private function typeLabel(WorkFolderLinkType $type): string
    {
        return match ($type) {
            WorkFolderLinkType::LIBRARY_ITEM => p__('input-value', 'Library item'),
            WorkFolderLinkType::CONVERSATION => p__('input-value', 'Conversation'),
            WorkFolderLinkType::SOURCE => p__('input-value', 'Source'),
            WorkFolderLinkType::ASSISTANT => p__('input-value', 'Assistant'),
            WorkFolderLinkType::FILE => p__('input-value', 'File'),
            WorkFolderLinkType::PRESET => p__('input-value', 'PromptKit'),
            WorkFolderLinkType::CANVAS => p__('input-value', 'Canvas'),
            WorkFolderLinkType::VOICE => p__('input-value', 'Voice'),
            WorkFolderLinkType::CLIENT_PRESENTATION => p__('input-value', 'Client presentation'),
        };
    }
}
