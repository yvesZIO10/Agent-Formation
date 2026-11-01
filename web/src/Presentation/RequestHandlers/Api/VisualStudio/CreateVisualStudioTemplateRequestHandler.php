<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\VisualStudio;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\VisualStudioTemplateResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/templates', method: RequestMethod::POST)]
class CreateVisualStudioTemplateRequestHandler extends VisualStudioProjectsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private VisualStudioProjectRepositoryInterface $projects
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'title' => 'required|string|max:255',
            'description' => 'sometimes|nullable|string|max:500',
            'category' => 'sometimes|nullable|string|max:80',
            'tags' => 'sometimes|array',
            'flow' => 'required|array',
            'visibility' => 'sometimes|nullable|string|in:private,published',
            'source_project_id' => 'sometimes|nullable|string|max:80',
        ]);

        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (object) ($request->getParsedBody() ?: []);
        $flow = $this->normalizeTemplateFlow($payload->flow ?? []);
        $metadata = $this->createTemplateMetadata($payload, $flow);

        $project = new VisualStudioProjectEntity(
            $workspace,
            $user,
            (string) $payload->title,
            $flow
        );
        $project->setMetadata($metadata);
        $project->setSchemaVersion((int) ($flow['version'] ?? 3));

        $this->projects->add($project)->flush();

        return new JsonResponse(new VisualStudioTemplateResource($project, $user), StatusCode::CREATED);
    }

    private function normalizeTemplateFlow(mixed $value): array
    {
        $flow = $this->normalizeArray($value);
        $nodes = is_array($flow['nodes'] ?? null) ? $flow['nodes'] : [];
        $edges = is_array($flow['edges'] ?? null) ? $flow['edges'] : [];

        return [
            'version' => max(1, (int) ($flow['version'] ?? 3)),
            'nodes' => array_values($nodes),
            'edges' => array_values($edges),
            'models' => is_array($flow['models'] ?? null) ? $flow['models'] : [],
            'viewport' => is_array($flow['viewport'] ?? null) ? $flow['viewport'] : null,
        ];
    }

    private function createTemplateMetadata(object $payload, array $flow): array
    {
        $tags = property_exists($payload, 'tags') && is_array($payload->tags)
            ? array_values(array_filter(array_map(static fn ($tag) => trim((string) $tag), $payload->tags)))
            : [];

        return [
            'document_type' => 'visual_studio_template',
            'source' => 'visual_studio',
            'source_project_id' => (string) ($payload->source_project_id ?? ''),
            'template_category' => trim((string) ($payload->category ?? 'custom')) ?: 'custom',
            'template_description' => trim((string) ($payload->description ?? '')),
            'template_edge_count' => count($flow['edges'] ?? []),
            'template_node_count' => count($flow['nodes'] ?? []),
            'template_published_at' => ($payload->visibility ?? '') === 'published' ? date(DATE_ATOM) : '',
            'template_system' => false,
            'template_tags' => array_slice($tags, 0, 8),
            'template_visibility' => ($payload->visibility ?? '') === 'published' ? 'published' : 'private',
        ];
    }
}
