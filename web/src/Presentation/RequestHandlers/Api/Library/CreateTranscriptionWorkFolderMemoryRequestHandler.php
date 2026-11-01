<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Application\Services\TranscriptionWorkFolderMemoryService;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\Resources\Api\WorkFolderItemResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Exceptions\WorkFolderNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/work-folder-memory', method: RequestMethod::POST)]
class CreateTranscriptionWorkFolderMemoryRequestHandler extends LibraryApi implements RequestHandlerInterface
{
    use AuthorizesWorkFolderAccess;

    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private TranscriptionWorkFolderMemoryService $service,
        private ?\AgentWork\Application\MissionSourceEvents $missionEvents = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'work_folder_id' => 'required|uuid',
            'title' => 'sometimes|string',
        ]);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (object) $request->getParsedBody();

        $transcription = $this->readTranscription((string) $request->getAttribute('id'));
        if (!$transcription->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'id');
        }

        try {
            $this->accessControl->denyUnlessGranted(
                Permission::LIBRARY_ITEM_READ,
                $user,
                $transcription
            );
        } catch (NotFoundException) {
            throw new NotFoundException(param: 'id');
        }

        $folder = $this->readWorkFolder((string) $payload->work_folder_id, $workspace);
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $folder);

        try {
            $item = $this->service->createMemoryItem(
                $transcription,
                $folder,
                $workspace,
                $user,
                property_exists($payload, 'title') ? (string) $payload->title : null
            );
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException(param: 'id');
        }

        // A meeting transcript kept in a folder starts that folder's routines (trou n°12).
        $this->missionEvents?->meetingFiled($folder, $transcription, (string) $item->getId());

        return new JsonResponse(new WorkFolderItemResource($item), StatusCode::CREATED);
    }

    private function readTranscription(string $id): TranscriptionEntity
    {
        try {
            $item = $this->dispatcher->dispatch(new ReadLibraryItemCommand(new Id($id)));
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException(param: 'id');
        }

        if ($item instanceof TranscriptionEntity) {
            return $item;
        }

        throw new NotFoundException(param: 'id');
    }

    private function readWorkFolder(string $id, WorkspaceEntity $workspace): WorkFolderEntity
    {
        try {
            $folder = $this->folders->ofId(new Id($id));
        } catch (WorkFolderNotFoundException $th) {
            throw new NotFoundException(param: 'work_folder_id', previous: $th);
        }

        if (!$folder->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'work_folder_id');
        }

        return $folder;
    }
}
