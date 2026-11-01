<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Progression\Domain\Entities\ActivityLearningSourceEntity;

class ActivityLearningSourceResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private ActivityLearningSourceEntity $source
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $source = $this->source;

        return [
            'object' => 'activity_learning_source',
            'id' => $source->getId(),
            'workspace_id' => $source->getWorkspace()->getId(),
            'user_id' => $source->getUser()->getId(),
            'source_type' => $source->getSourceType()->value,
            'source_id' => $source->getSourceId(),
            'source_title' => $source->getSourceTitle(),
            'source_text' => $source->getSourceText(),
            'sensitivity_level' => $source->getSensitivityLevel()->value,
            'metadata' => $source->getMetadata(),
            'created_at' => new DateTimeResource($source->getCreatedAt()),
        ];
    }
}
