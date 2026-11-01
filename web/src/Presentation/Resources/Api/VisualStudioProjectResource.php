<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;

class VisualStudioProjectResource implements JsonSerializable
{
    use Traits\TwigResource;
    use Traits\SerializesResourceAccess;

    public function __construct(
        private VisualStudioProjectEntity $project
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $project = $this->project;

        return [
            'object' => 'visual_studio_project',
            'id' => $project->getId(),
            'workspace_id' => $project->getWorkspace()->getId(),
            'user_id' => $project->getUser()->getId(),
            'title' => $project->getTitle(),
            'flow' => $project->getFlow(),
            'metadata' => $project->getMetadata(),
            'schema_version' => $project->getSchemaVersion(),
            'status' => $project->getStatus(),
            'created_at' => new DateTimeResource($project->getCreatedAt()),
            'updated_at' => new DateTimeResource($project->getUpdatedAt()),
            ...$this->resourceAccessEnvelope($project),
        ];
    }
}
