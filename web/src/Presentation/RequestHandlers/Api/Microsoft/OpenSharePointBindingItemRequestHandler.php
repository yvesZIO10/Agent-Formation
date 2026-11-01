<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

#[Route(path:'/bindings/[uuid:binding_id]/items/[*:item_id]/open', method:RequestMethod::GET)]final class OpenSharePointBindingItemRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(private SharePointBindingRepositoryInterface $bindings, private WorkFolderAccessControl $access, private WorkspaceKnowledgeAccessControl $knowledge, private MicrosoftWorkspaceIdentityRepositoryInterface $identities, private SharePointBrowserInterface $browser, private SharePointUrlPolicy $urls, private ?SecurityAuditTrail $audit = null)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
/** @var UserEntity $user */$user = $request->getAttribute(UserEntity::class);
        $workspaceId = new Id((string)$request->getAttribute('workspace_id'));
        $this->knowledge->denyUnlessGranted(Permission::WORKSPACE_READ, $user, (string) $workspaceId);
        $binding = $this->bindings->findForWorkspaceAndId($workspaceId, new Id((string)$request->getAttribute('binding_id')));
        if ($binding === null) {
            throw new NotFoundException();
        }
        $this->access->denyUnlessGranted(Permission::WORK_FOLDER_READ, $user, $binding->getWorkFolder());
        $connection = $binding->getSite()->getConnection();
        if ($connection->getDelegatedClientId() === null) {
            throw new NotFoundException();
        }
        $identity = $this->identities->findForWorkspaceConnectionAndUser($workspaceId, $connection, $user);
        if ($identity === null) {
            throw new NotFoundException();
        }
        $context = new GraphSecurityContext($workspaceId, $connection->getId(), $connection->getTenantId(), $connection->getDelegatedClientId(), GraphAccessMode::DELEGATED, 'open', $identity->getObjectId());
        $item = $this->browser->itemWithinRoot(
            $context,
            $binding->getDrive(),
            (string) $request->getAttribute('item_id'),
            $binding->getFolderItemId(),
        );
        $url = $this->urls->canonicalize($item->webUrl);
        $binding->touchAccess();
        $this->audit?->recordBestEffort('microsoft.sharepoint.open', 'success', 'user', (string)$user->getId(), 'sharepoint_item', substr(hash('sha256', $item->id), 0, 16), (string)$workspaceId, []);
        return(new RedirectResponse($url))->withHeader('Cache-Control', 'no-store');
    }
}
