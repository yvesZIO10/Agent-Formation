<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Assistant\Domain\Exceptions\AssistantNotFoundException;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Presentation\Validation\ValidationException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;
use Workspace\Domain\Entities\WorkspaceEntity;

trait ValidatesWorkFolderLinkTarget
{
    private function assertLinkTargetBelongsToWorkspace(
        WorkFolderLinkType $type,
        Id $resourceId,
        WorkspaceEntity $workspace,
        UserEntity $user,
        LibraryItemRepositoryInterface $libraryItems,
        DataUnitRepositoryInterface $dataUnits,
        AssistantRepositoryInterface $assistants
    ): void {
        match ($type) {
            WorkFolderLinkType::LIBRARY_ITEM => $this->assertLibraryItemBelongsToWorkspace(
                $resourceId,
                $workspace,
                $user,
                $libraryItems
            ),
            WorkFolderLinkType::CONVERSATION => $this->assertConversationBelongsToWorkspace(
                $resourceId,
                $workspace,
                $user,
                $libraryItems
            ),
            WorkFolderLinkType::SOURCE => $this->assertDataUnitBelongsToWorkspace(
                $resourceId,
                $workspace->getId(),
                $dataUnits,
                LinkUnitEntity::class
            ),
            WorkFolderLinkType::FILE => $this->assertDataUnitBelongsToWorkspace(
                $resourceId,
                $workspace->getId(),
                $dataUnits,
                FileUnitEntity::class
            ),
            WorkFolderLinkType::ASSISTANT => $this->assertAssistantBelongsToWorkspace(
                $resourceId,
                $workspace->getId(),
                $assistants
            ),
            default => throw new ValidationException(
                'This linked object type requires the unified access service.',
                'type'
            ),
        };
    }

    private function linkMetadataFromPayload(object $payload): ?array
    {
        if (!property_exists($payload, 'metadata') || $payload->metadata === null) {
            return null;
        }

        if (is_array($payload->metadata)) {
            return $payload->metadata;
        }

        if (is_object($payload->metadata)) {
            $metadata = json_decode(json_encode($payload->metadata), true);
            return is_array($metadata) ? $metadata : null;
        }

        return null;
    }

    private function assertLibraryItemBelongsToWorkspace(
        Id $resourceId,
        WorkspaceEntity $workspace,
        UserEntity $user,
        LibraryItemRepositoryInterface $libraryItems
    ): void {
        try {
            $item = $libraryItems->ofId($resourceId);
        } catch (LibraryItemNotFoundException $th) {
            throw new ValidationException('Linked object was not found.', 'resource_id', previous: $th);
        }

        if (
            !$this->sameWorkspace($item->getWorkspace(), $workspace->getId())
            || !(new LibraryItemReadPolicy())->isGranted($user, $item, $workspace)
        ) {
            throw new ValidationException('Linked object was not found.', 'resource_id');
        }
    }

    private function assertConversationBelongsToWorkspace(
        Id $resourceId,
        WorkspaceEntity $workspace,
        UserEntity $user,
        LibraryItemRepositoryInterface $libraryItems
    ): void {
        try {
            $item = $libraryItems->ofId($resourceId);
        } catch (LibraryItemNotFoundException $th) {
            throw new ValidationException('Linked object was not found.', 'resource_id', previous: $th);
        }

        if (
            !($item instanceof ConversationEntity)
            || !$this->sameWorkspace($item->getWorkspace(), $workspace->getId())
            || !(new LibraryItemReadPolicy())->isGranted($user, $item, $workspace)
        ) {
            throw new ValidationException('Linked object was not found.', 'resource_id');
        }
    }

    /**
     * @param class-string<FileUnitEntity|LinkUnitEntity> $expectedClass
     */
    private function assertDataUnitBelongsToWorkspace(
        Id $resourceId,
        Id $workspaceId,
        DataUnitRepositoryInterface $dataUnits,
        string $expectedClass
    ): void {
        try {
            $unit = $dataUnits->ofId($resourceId);
        } catch (DataUnitNotFoundException $th) {
            throw new ValidationException('Linked object was not found.', 'resource_id', previous: $th);
        }

        if (
            !($unit instanceof $expectedClass)
            || !$this->sameWorkspace($unit->getWorkspace(), $workspaceId)
        ) {
            throw new ValidationException('Linked object was not found.', 'resource_id');
        }
    }

    private function assertAssistantBelongsToWorkspace(
        Id $resourceId,
        Id $workspaceId,
        AssistantRepositoryInterface $assistants
    ): void {
        try {
            $assistant = $assistants->ofId($resourceId);
        } catch (AssistantNotFoundException $th) {
            throw new ValidationException('Linked object was not found.', 'resource_id', previous: $th);
        }

        if (!$this->sameWorkspace($assistant->getWorkspace(), $workspaceId)) {
            throw new ValidationException('Linked object was not found.', 'resource_id');
        }
    }

    private function sameWorkspace(?WorkspaceEntity $resourceWorkspace, Id $workspaceId): bool
    {
        return $resourceWorkspace === null
            || $resourceWorkspace->getId()->equals($workspaceId);
    }
}
