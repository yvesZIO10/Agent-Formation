<?php

declare(strict_types=1);

namespace Presentation\Services;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Domain\ValueObjects\SortParameter;
use Presentation\Resources\Api\ConversationSummaryResource;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final readonly class BrainstormConversationList
{
    public function __construct(
        private LibraryItemRepositoryInterface $libraryItems,
    ) {
    }

    /**
     * @return list<ConversationSummaryResource>
     */
    public function forModule(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $module,
        int $limit,
    ): array {
        $threads = $this->libraryItems
            ->filterByWorkspace($workspace)
            ->filterByUser($user)
            ->filterByType(ItemType::CONVERSATION)
            ->filterByMetaValue('brainstorm_module', $module)
            ->excludeTemporary()
            ->sort(SortDirection::DESC, SortParameter::UPDATED_AT);

        // Pinned threads always come back, however old: the panel shows them
        // in their own section above the most recent ones.
        $pinned = [];
        foreach ($threads->filterByPinned()->slice(0, $limit) as $item) {
            if ($item instanceof ConversationEntity) {
                $pinned[] = new ConversationSummaryResource($item);
            }
        }

        // Pinned rows can sit among the latest ones: read enough to still
        // fill $limit recent rows once they are skipped.
        $recent = [];
        foreach ($threads->slice(0, $limit + count($pinned)) as $item) {
            if ($item instanceof ConversationEntity && !$item->isPinned() && count($recent) < $limit) {
                $recent[] = new ConversationSummaryResource($item);
            }
        }

        return [...$pinned, ...$recent];
    }
}
