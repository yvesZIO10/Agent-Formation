<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[Route(path: '/bindings/[uuid:binding_id]/children', method: RequestMethod::GET)]
final class BrowseSharePointBindingRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private SharePointBindingRepositoryInterface $bindings,
        private WorkFolderAccessControl $access,
        private WorkspaceKnowledgeAccessControl $knowledge,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private SharePointBrowserInterface $browser,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $workspaceId = new Id((string) $request->getAttribute('workspace_id'));
        $this->knowledge->denyUnlessGranted(Permission::WORKSPACE_READ, $actor, (string) $workspaceId);
        $binding = $this->bindings->findForWorkspaceAndId(
            $workspaceId,
            new Id((string) $request->getAttribute('binding_id')),
        );
        if ($binding === null || $binding->getSite()->getConnection()->getDelegatedClientId() === null) {
            throw new NotFoundException();
        }
        $this->access->denyUnlessGranted(Permission::WORK_FOLDER_READ, $actor, $binding->getWorkFolder());
        $connection = $binding->getSite()->getConnection();
        $identity = $this->identities->findForWorkspaceConnectionAndUser(
            $workspaceId,
            $connection,
            $actor,
        );
        if ($identity === null) {
            throw new NotFoundException();
        }
        $query = $request->getQueryParams();
        $parentId = is_string($query['parent_id'] ?? null)
            ? $query['parent_id']
            : $binding->getFolderItemId();
        $context = new GraphSecurityContext(
            $workspaceId,
            $connection->getId(),
            $connection->getTenantId(),
            $connection->getDelegatedClientId(),
            GraphAccessMode::DELEGATED,
            'binding_browse',
            $identity->getObjectId(),
        );
        $page = $this->browser->children(
            $context,
            $binding->getDrive(),
            $parentId,
            is_string($query['continuation'] ?? null) ? $query['continuation'] : null,
            min(200, max(1, (int) ($query['limit'] ?? 50))),
            $binding->getFolderItemId(),
        );
        $breadcrumbs = array_map(
            static fn($item) => ['id' => $item->id, 'name' => $item->displayName],
            $this->browser->breadcrumbs(
                $context,
                $binding->getDrive(),
                $parentId,
                $binding->getFolderItemId(),
            ),
        );
        $items = array_map(
            static fn($item) => [
                'id' => $item->id,
                'name' => $item->displayName,
                'type' => $item->folder ? 'folder' : 'file',
                'size' => $item->size,
                'etag' => $item->etag,
                'modified_at' => $item->modifiedAt?->format(DATE_ATOM),
                'parent_id' => $item->parentId,
            ],
            $page->items,
        );

        return new JsonResponse([
            'data' => $items,
            'breadcrumbs' => $breadcrumbs,
            'continuation' => $page->continuation,
            'correlation_id' => $page->correlationId,
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
