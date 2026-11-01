<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[Route(path: '/sites/[uuid:site_id]/drives', method: RequestMethod::GET)]
final class ListSharePointDrivesRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(private WorkspaceKnowledgeAccessControl $access, private SharePointSiteConnectionRepositoryInterface $sites, private MicrosoftWorkspaceIdentityRepositoryInterface $identities, private SharePointBrowserInterface $browser)
    {
    }
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */ $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(Permission::WORKSPACE_OWNER, $user, (string)$request->getAttribute('workspace_id'));
        $site = $this->sites->findForWorkspaceAndId($workspace->getId(), new Id((string)$request->getAttribute('site_id')));
        if ($site === null || !$site->isActive() || $site->getConnection()->getDelegatedClientId() === null) {
            throw new NotFoundException();
        } $identity = $this->identities->findForWorkspaceConnectionAndUser($workspace->getId(), $site->getConnection(), $user);
        if ($identity === null) {
            throw new NotFoundException();
        }
        $context = new GraphSecurityContext($workspace->getId(), $site->getConnection()->getId(), $site->getConnection()->getTenantId(), $site->getConnection()->getDelegatedClientId(), GraphAccessMode::DELEGATED, 'browse', $identity->getObjectId());
        $items = array_map(static fn($drive)=>['id' => $drive->id,'name' => $drive->displayName,'type' => $drive->type,'web_url' => $drive->webUrl], $this->browser->drives($context, $site->getSiteId()));
        return new JsonResponse(['data' => $items], headers:['Cache-Control' => 'no-store']);
    }
}
