<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\VisualStudio;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\VisualStudioProjectResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/', method: RequestMethod::POST)]
class CreateVisualStudioProjectRequestHandler extends VisualStudioProjectsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private VisualStudioProjectRepositoryInterface $projects,
        private WorkFolderRepositoryInterface $folders
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'title' => 'sometimes|nullable|string|max:255',
            'flow' => 'sometimes|array',
            'metadata' => 'sometimes|nullable|array',
            'schema_version' => 'sometimes|integer',
        ]);

        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (object) ($request->getParsedBody() ?: []);
        $title = property_exists($payload, 'title') && $payload->title
            ? (string) $payload->title
            : __('Untitled canvas');

        $project = new VisualStudioProjectEntity(
            $workspace,
            $user,
            $title,
            property_exists($payload, 'flow') ? $this->normalizeArray($payload->flow) : []
        );

        if (property_exists($payload, 'metadata')) {
            $metadata = $this->normalizeProjectMetadata(
                $payload->metadata,
                $this->folders,
                $workspace,
                $user
            );
            $project->setMetadata($metadata);
            $project->setWorkFolder($this->folderFromMetadata($metadata, $this->folders));
        }

        if (property_exists($payload, 'schema_version')) {
            $project->setSchemaVersion((int) $payload->schema_version);
        }

        $this->projects->add($project)->flush();

        return new JsonResponse(new VisualStudioProjectResource($project), StatusCode::CREATED);
    }
}
