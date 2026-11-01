<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use ValueError;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Resources\Api\WorkFolderResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Exceptions\WorkFolderNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/', method: RequestMethod::POST)]
class CreateWorkFolderRequestHandler extends WorkFoldersApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderService $service,
        private ?WorkspaceAccessControl $workspaces = null,
        private ?\AgentWork\Application\MissionSourceEvents $missionEvents = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'name' => 'required|string',
            'type' => 'required|string|in:client,project,team',
            'summary' => 'string',
            'status' => 'string|in:active,archived',
            'parent_id' => 'sometimes|nullable|uuid',
            'website' => 'sometimes|nullable|string',
            'industry' => 'sometimes|nullable|string',
            'primary_need' => 'sometimes|nullable|string',
        ]);

        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $workspace);

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $payload = (object) $request->getParsedBody();
        try {
            $type = WorkFolderType::from($payload->type);
            $status = property_exists($payload, 'status') && $payload->status
                ? WorkFolderStatus::from($payload->status)
                : WorkFolderStatus::ACTIVE;
        } catch (ValueError $th) {
            throw new ValidationException('Invalid work folder type.', 'type', previous: $th);
        }
        // A team is created by the workspace owner or a manager (trou n°7, Yves 23/10).
        if ($type === WorkFolderType::TEAM && !$this->workspaces?->canManageWorkspace($user, $workspace)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
        $summary = property_exists($payload, 'summary') ? ($payload->summary ?: null) : null;
        $parent = $this->parentFromPayload($payload, $workspace, $request);

        try {
            $folder = $this->service->create(
                $workspace,
                $type,
                $payload->name,
                $user,
                $summary,
                $status,
                $parent
            );

            if ($type === WorkFolderType::CLIENT) {
                if (property_exists($payload, 'website')) {
                    $folder->setClientWebsite($payload->website ?: null);
                }

                if (property_exists($payload, 'industry')) {
                    $folder->setClientIndustry($payload->industry ?: null);
                }

                if (property_exists($payload, 'primary_need')) {
                    $folder->setClientPrimaryNeed($payload->primary_need ?: null);
                }

                $this->folders->flush();
            }
        } catch (InvalidArgumentException $th) {
            throw new ValidationException(
                'Invalid work folder configuration.',
                'type',
                previous: $th,
            );
        }

        // A folder created inside another starts the parent's routines that listen to it (trou n°12).
        $this->missionEvents?->folderCreated($folder);

        return new JsonResponse(new WorkFolderResource($folder), StatusCode::CREATED);
    }

    private function parentFromPayload(
        object $payload,
        WorkspaceEntity $workspace,
        ServerRequestInterface $request,
    ): ?WorkFolderEntity {
        if (!property_exists($payload, 'parent_id') || !$payload->parent_id) {
            return null;
        }

        try {
            $parent = $this->folders->ofId(new Id($payload->parent_id));
        } catch (WorkFolderNotFoundException $th) {
            throw new ValidationException('Parent work folder was not found.', 'parent_id', previous: $th);
        }

        if (!$parent->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new ValidationException('Parent work folder was not found.', 'parent_id');
        }
        // Only inside a folder one may change, as « Move » already checks: knowing a team's id
        // did not let anyone file a client into it (27/10).
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $parent);

        return $parent;
    }
}
