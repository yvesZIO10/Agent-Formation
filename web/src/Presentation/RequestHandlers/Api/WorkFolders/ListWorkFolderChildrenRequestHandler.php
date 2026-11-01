<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessQueryScope;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\CollectionCursorPagination;
use Presentation\Resources\Api\WorkFolderResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/[uuid:id]/children', method: RequestMethod::GET)]
class ListWorkFolderChildrenRequestHandler extends WorkFoldersApi implements RequestHandlerInterface
{
    use FindsWorkFolder;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private ?AccessQueryScope $accessScope = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'id', Permission::WORK_FOLDER_READ);
        $pagination = CollectionCursorPagination::fromParams($request->getQueryParams());
        $children = $this->folders
            ->filterByParent($folder)
            ->filterNotTrashed();

        // Same rule as the folder list: a child shared with fewer people
        // than its parent stays hidden from the others.
        $user = $request->getAttribute(UserEntity::class);
        if (
            AccessPolicyMode::current() === AccessPolicyMode::ENFORCE
            && $this->accessScope !== null
            && $user instanceof UserEntity
        ) {
            $children = $children->filterById(
                $this->accessScope->ids(ResourceType::WORK_FOLDER, $user, $folder->getWorkspace())
            );
        }

        $children = $children
            ->sortByCreated(\Shared\Domain\ValueObjects\SortDirection::DESC)
            ->setMaxResults(new MaxResults($pagination->fetchLimit()));
        $page = $pagination->page($children);

        $res = new ListResource(meta: $page['meta']);
        foreach ($page['items'] as $child) {
            $res->pushData(new WorkFolderResource($child));
        }

        return new JsonResponse($res);
    }
}
