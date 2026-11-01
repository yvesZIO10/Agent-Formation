<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointConnectionService;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[Route(path:'/sites/[uuid:site_id]/drive', method:RequestMethod::PUT)]final class SelectSharePointDriveRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(private Validator $validator, private WorkspaceKnowledgeAccessControl $access, private SharePointSiteConnectionRepositoryInterface $sites, private MicrosoftWorkspaceIdentityRepositoryInterface $identities, private SharePointConnectionService $service)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, ['drive_id' => 'required|string|max:255','root_item_id' => 'string|max:255']);
    /** @var UserEntity $user */$user = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(Permission::WORKSPACE_OWNER, $user, (string)$request->getAttribute('workspace_id'));
        $site = $this->sites->findForWorkspaceAndId($workspace->getId(), new Id((string)$request->getAttribute('site_id')));
        if ($site === null || $site->getConnection()->getDelegatedClientId() === null) {
            throw new NotFoundException();
        }
        $identity = $this->identities->findForWorkspaceConnectionAndUser($workspace->getId(), $site->getConnection(), $user);
        if ($identity === null) {
            throw new NotFoundException();
        }
        /** @var object{drive_id:string,root_item_id?:string} $body */
        $body = $request->getParsedBody();
        $context = new GraphSecurityContext($workspace->getId(), $site->getConnection()->getId(), $site->getConnection()->getTenantId(), $site->getConnection()->getDelegatedClientId(), GraphAccessMode::DELEGATED, 'drive_select', $identity->getObjectId());
        $drive = $this->service->selectDrive($user, $context, $site, $body->drive_id, $body->root_item_id ?? null);
        return new JsonResponse(['id' => (string)$drive->getId(),'state' => $drive->getState()->value,'drive_ref' => substr(hash('sha256', $drive->getDriveId()), 0, 12),'name' => $drive->getDisplayName()], headers:['Cache-Control' => 'no-store']);
    }
}
