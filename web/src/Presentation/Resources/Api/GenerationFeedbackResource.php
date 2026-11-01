<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\GenerationFeedbackEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

final class GenerationFeedbackResource implements JsonSerializable
{
    public function __construct(private GenerationFeedbackEntity $feedback)
    {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->feedback->getId(),
            'library_item_id' => $this->feedback->getLibraryItem()->getId(),
            'sentiment' => $this->feedback->getSentiment(),
            'category' => $this->feedback->getCategory(),
            'comment' => $this->feedback->getComment(),
            'surface' => $this->feedback->getSurface(),
            'result_type' => $this->feedback->getResultType(),
            'status' => $this->feedback->getStatus(),
            'created_at' => new DateTimeResource($this->feedback->getCreatedAt()),
            'updated_at' => new DateTimeResource($this->feedback->getUpdatedAt()),
        ];
    }
}
