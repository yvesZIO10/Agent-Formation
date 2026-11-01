<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointConnectionService;
use Microsoft\Application\SharePoint\SharePointWorkFolderAlreadyBoundException;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointDriveSelectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path:'/drives/[uuid:drive_id]/bindings', method:RequestMethod::POST)]final class CreateSharePointBindingRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(private Validator $validator, private WorkFolderRepositoryInterface $folders, private WorkFolderAccessControl $access, private WorkspaceKnowledgeAccessControl $knowledge, private SharePointDriveSelectionRepositoryInterface $drives, private MicrosoftWorkspaceIdentityRepositoryInterface $identities, private SharePointConnectionService $service)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'work_folder_id' => 'required|uuid',
            'folder_item_id' => 'nullable|string|max:255',
            'display_path' => 'required|string|max:1024',
            'include_subfolders' => 'sometimes|boolean',
        ]);
    /** @var UserEntity $user */$user = $request->getAttribute(UserEntity::class);
        $workspaceId = new Id((string)$request->getAttribute('workspace_id'));
        $this->knowledge->denyUnlessGranted(Permission::WORKSPACE_OWNER, $user, (string) $workspaceId);
    /** @var object{work_folder_id:string,folder_item_id?:string,display_path:string} $body */$body = $request->getParsedBody();
        $folder = $this->folders->ofId(new Id($body->work_folder_id));
        if (!$folder->getWorkspace()->getId()->equals($workspaceId)) {
            throw new NotFoundException();
        }
        $this->access->denyUnlessGranted(Permission::WORK_FOLDER_EDIT, $user, $folder);
        $drive = $this->drives->findForWorkspaceAndId($workspaceId, new Id((string)$request->getAttribute('drive_id')));
        if ($drive === null || $drive->getSite()->getConnection()->getDelegatedClientId() === null) {
            throw new NotFoundException();
        }
        $identity = $this->identities->findForWorkspaceConnectionAndUser($workspaceId, $drive->getSite()->getConnection(), $user);
        if ($identity === null) {
            throw new NotFoundException();
        }
        $context = new GraphSecurityContext($workspaceId, $drive->getSite()->getConnection()->getId(), $drive->getSite()->getConnection()->getTenantId(), $drive->getSite()->getConnection()->getDelegatedClientId(), GraphAccessMode::DELEGATED, 'binding', $identity->getObjectId());
        try {
            $binding = $this->service->bind(
                $user,
                $folder,
                $drive,
                $context,
                $body->folder_item_id ?? '',
                $body->display_path,
                (bool) ($body->include_subfolders ?? true),
            );
        } catch (SharePointWorkFolderAlreadyBoundException $exception) {
            throw new HttpException(
                'This folder, or a folder above or below it, already imports these SharePoint files.',
                StatusCode::CONFLICT,
                'work_folder_id',
                $exception,
                'WORK_FOLDER_ALREADY_BOUND_TO_SHAREPOINT',
                ['action' => 'choose_another_work_folder'],
            );
        }
        return new JsonResponse(['id' => (string)$binding->getId(),'state' => $binding->getState()->value], headers:['Cache-Control' => 'no-store']);
    }
}
