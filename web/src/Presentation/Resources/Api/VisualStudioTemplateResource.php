<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;

class VisualStudioTemplateResource implements JsonSerializable
{
    public function __construct(
        private VisualStudioProjectEntity $project,
        private ?UserEntity $viewer = null
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $project = $this->project;
        $flow = $project->getFlow();
        $metadata = $project->getMetadata() ?? [];
        $nodes = is_array($flow['nodes'] ?? null) ? $flow['nodes'] : [];
        $edges = is_array($flow['edges'] ?? null) ? $flow['edges'] : [];
        $isOwner = $this->viewer
            ? $project->getUser()->getId()->equals($this->viewer->getId())
            : true;

        return [
            'object' => 'visual_studio_template',
            'id' => $project->getId(),
            'title' => $project->getTitle(),
            'description' => (string) ($metadata['template_description'] ?? __('Saved canvas')),
            'category' => (string) ($metadata['template_category'] ?? 'custom'),
            'tags' => is_array($metadata['template_tags'] ?? null) ? array_values($metadata['template_tags']) : [],
            'nodes' => $nodes,
            'edges' => $edges,
            'models' => is_array($flow['models'] ?? null) ? $flow['models'] : [],
            'viewport' => is_array($flow['viewport'] ?? null) ? $flow['viewport'] : null,
            'node_count' => (int) ($metadata['template_node_count'] ?? count($nodes)),
            'edge_count' => (int) ($metadata['template_edge_count'] ?? count($edges)),
            'source_project_id' => (string) ($metadata['source_project_id'] ?? ''),
            'created_by' => $this->author($project->getUser()),
            'is_owner' => $isOwner,
            'published_at' => (string) ($metadata['template_published_at'] ?? ''),
            'system' => (bool) ($metadata['template_system'] ?? false),
            'visibility' => (string) ($metadata['template_visibility'] ?? 'private'),
            'created_at' => new DateTimeResource($project->getCreatedAt()),
            'updated_at' => new DateTimeResource($project->getUpdatedAt()),
        ];
    }

    private function author(UserEntity $user): array
    {
        $first = trim($user->getFirstName()->value);
        $last = trim($user->getLastName()->value);
        $name = trim($first . ' ' . $last) ?: 'User';

        return [
            'id' => (string) $user->getId(),
            'name' => $name,
            'avatar' => 'https://www.gravatar.com/avatar/'
                . md5((string) $user->getId()) . '?d=blank',
        ];
    }
}
