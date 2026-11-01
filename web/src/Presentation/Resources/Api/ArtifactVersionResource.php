<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\ArtifactVersionEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

class ArtifactVersionResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private ArtifactVersionEntity $version
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $version = $this->version;
        $content = $version->getContent()->value;

        return [
            'object' => 'artifact_version',
            'id' => $version->getId(),
            'version' => $version->getVersion(),
            'content' => $version->getContent(),
            'size' => $content === null ? 0 : strlen($content),
            'created_at' => new DateTimeResource($version->getCreatedAt()),
        ];
    }
}
