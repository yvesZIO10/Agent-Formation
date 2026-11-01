<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\EditorDocumentRevisionEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

final class EditorDocumentRevisionResource implements JsonSerializable
{
    public function __construct(
        private EditorDocumentRevisionEntity $revision
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->revision->getId(),
            'title' => $this->revision->getTitle(),
            'version' => $this->revision->getVersion(),
            'reason' => $this->revision->getReason(),
            'character_count' => strlen(strip_tags($this->revision->getContent())),
            'created_at' => new DateTimeResource($this->revision->getCreatedAt()),
            'updated_at' => $this->revision->getUpdatedAt()
                ? new DateTimeResource($this->revision->getUpdatedAt())
                : null,
            'user' => new UserResource($this->revision->getUser()),
        ];
    }
}
