<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\VisualStudio;

use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessPolicyMode;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\VisualStudioProjectResource;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateVisualStudioProjectRequestHandler extends VisualStudioProjectsApi implements RequestHandlerInterface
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
            'status' => 'sometimes|string|in:active,archived',
            'expected_updated_at' => 'sometimes|nullable|integer',
        ]);

        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (object) ($request->getParsedBody() ?: []);
        $project = $this->findProject(
            $this->projects,
            (string) $request->getAttribute('id'),
            $workspace,
            $user,
            AccessCapability::EDIT,
        );

        // Deux onglets, deux sauvegardes : celle qui repose sur une version
        // périmée est refusée plutôt que d'écraser l'autre en silence.
        $expected = $payload->expected_updated_at ?? null;
        $current = $project->getUpdatedAt()?->getTimestamp();
        if (is_numeric($expected) && $current !== null && (int) $expected !== $current) {
            throw new HttpException(
                'This canvas was changed elsewhere. Reload it before continuing.',
                StatusCode::CONFLICT,
                'expected_updated_at',
                errorCode: 'visual_studio_project_conflict',
                details: ['updated_at' => $current],
            );
        }

        if (property_exists($payload, 'title')) {
            $project->setTitle((string) ($payload->title ?: __('Untitled canvas')));
        }

        if (property_exists($payload, 'flow')) {
            $project->setFlow($this->normalizeArray($payload->flow));
        }

        if (property_exists($payload, 'metadata')) {
            $metadata = $this->normalizeProjectMetadata(
                $payload->metadata,
                $this->folders,
                $workspace,
                $user,
                $project->getMetadata()
            );
            $destination = $this->folderFromMetadata($metadata, $this->folders);
            $currentFolderId = $project->getWorkFolder()
                ? (string) $project->getWorkFolder()->getId()
                : null;
            $destinationFolderId = $destination ? (string) $destination->getId() : null;
            if (
                AccessPolicyMode::current() === AccessPolicyMode::ENFORCE
                && $currentFolderId !== $destinationFolderId
            ) {
                throw new ValidationException(
                    'Preview and confirm access changes through the move endpoint.',
                    'metadata.work_folder_id',
                );
            }
            $project->setMetadata($metadata);
            if (AccessPolicyMode::current() !== AccessPolicyMode::ENFORCE) {
                $project->setWorkFolder($destination);
            }
        }

        if (property_exists($payload, 'schema_version')) {
            $project->setSchemaVersion((int) $payload->schema_version);
        }

        if (property_exists($payload, 'status')) {
            $project->setStatus((string) $payload->status);
        }

        $this->projects->flush();

        return new JsonResponse(new VisualStudioProjectResource($project));
    }
}
