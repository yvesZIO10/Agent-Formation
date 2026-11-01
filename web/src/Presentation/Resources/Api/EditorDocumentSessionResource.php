<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\EditorDocumentSessionEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

final class EditorDocumentSessionResource implements JsonSerializable
{
    public function __construct(
        private EditorDocumentSessionEntity $session
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->session->getId(),
            'tab_id' => $this->session->getTabId(),
            'mode' => $this->session->getMode(),
            'focused_block_id' => $this->session->getFocusedBlockId(),
            'selection_excerpt' => $this->session->getSelectionExcerpt(),
            'created_at' => new DateTimeResource($this->session->getCreatedAt()),
            'last_seen_at' => new DateTimeResource($this->session->getLastSeenAt()),
            'user' => new UserResource($this->session->getUser()),
        ];
    }
}
