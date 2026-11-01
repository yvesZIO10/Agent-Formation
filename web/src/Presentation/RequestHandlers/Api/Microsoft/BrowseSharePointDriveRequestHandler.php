<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointDriveSelectionRepositoryInterface;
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

#[Route(path: '/drives/[uuid:drive_id]/children', method: RequestMethod::GET)]
final class BrowseSharePointDriveRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(private WorkspaceKnowledgeAccessControl $access, private SharePointDriveSelectionRepositoryInterface $drives, private MicrosoftWorkspaceIdentityRepositoryInterface $identities, private SharePointBrowserInterface $browser)
    {
    }
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */$user = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(Permission::WORKSPACE_OWNER, $user, (string)$request->getAttribute('workspace_id'));
        $drive = $this->drives->findForWorkspaceAndId($workspace->getId(), new Id((string)$request->getAttribute('drive_id')));
        if ($drive === null || $drive->getSite()->getConnection()->getDelegatedClientId() === null) {
            throw new NotFoundException();
        }$identity = $this->identities->findForWorkspaceConnectionAndUser($workspace->getId(), $drive->getSite()->getConnection(), $user);
        if ($identity === null) {
            throw new NotFoundException();
        }$q = $request->getQueryParams();
        $context = new GraphSecurityContext($workspace->getId(), $drive->getSite()->getConnection()->getId(), $drive->getSite()->getConnection()->getTenantId(), $drive->getSite()->getConnection()->getDelegatedClientId(), GraphAccessMode::DELEGATED, 'browse', $identity->getObjectId());
        $page = $this->browser->children($context, $drive, is_string($q['parent_id'] ?? null) ? $q['parent_id'] : null, is_string($q['continuation'] ?? null) ? $q['continuation'] : null, min(200, max(1, (int)($q['limit'] ?? 50))));
        $parentId = is_string($q['parent_id'] ?? null)
            ? $q['parent_id']
            : $drive->getRootItemId();
        $breadcrumbs = $parentId === null ? [] : array_map(
            static fn($item) => [
                'id' => $item->id,
                'name' => $item->displayName,
            ],
            $this->browser->breadcrumbs($context, $drive, $parentId),
        );
        $items = array_map(static fn($item)=>['id' => $item->id,'name' => $item->displayName,'type' => $item->folder ? 'folder' : 'file','size' => $item->size,'etag' => $item->etag,'modified_at' => $item->modifiedAt?->format(DATE_ATOM),'web_url' => $item->webUrl,'parent_id' => $item->parentId], $page->items);
        return new JsonResponse(['data' => $items,'breadcrumbs' => $breadcrumbs,'continuation' => $page->continuation,'correlation_id' => $page->correlationId], headers:['Cache-Control' => 'no-store']);
    }
}
