<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkSystems;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Application\WorkSystems\BlockRegistry;
use WorkFolder\Application\WorkSystems\WorkSystemBlueprintGenerator;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Exceptions\WorkFolderNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/drafts', method: RequestMethod::POST)]
class CreateWorkSystemDraftRequestHandler extends WorkSystemsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private WorkSystemBlueprintGenerator $generator,
        private BlockRegistry $registry
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'prompt' => 'required|string',
            'profile' => 'sometimes|nullable|string',
            'root_name' => 'sometimes|nullable|string',
            'context' => 'sometimes|nullable|string',
            'deadline' => 'sometimes|nullable|string',
            'root_folder_id' => 'sometimes|nullable|uuid',
        ]);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $workspace);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (array) $request->getParsedBody();

        try {
            $root = $this->rootFromPayload($payload, $workspace);
            $blueprint = $this->generator->generate($workspace, $user, $payload, $root);
        } catch (InvalidArgumentException $th) {
            throw new ValidationException(
                'Unable to generate a valid work system blueprint.',
                'blueprint',
                previous: $th,
            );
        }

        return new JsonResponse([
            'object' => 'work_system_draft',
            'blueprint' => $blueprint,
            'catalog' => $this->registry->definitions(),
        ]);
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function rootFromPayload(array $payload, WorkspaceEntity $workspace): ?WorkFolderEntity
    {
        $id = trim((string) ($payload['root_folder_id'] ?? ''));
        if ($id === '') {
            return null;
        }

        try {
            $folder = $this->folders->ofId(new Id($id));
        } catch (WorkFolderNotFoundException $th) {
            throw new ValidationException('Root work folder was not found.', 'root_folder_id', previous: $th);
        }

        if (!$folder->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new ValidationException('Root work folder was not found.', 'root_folder_id');
        }

        return $folder;
    }
}
