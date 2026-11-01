<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Links;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\CollectionCursorPagination;
use Presentation\Resources\Api\WorkFolderLinkResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use User\Domain\Entities\UserEntity;
use WorkFolder\Application\Services\WorkFolderLinkResolver;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/', method: RequestMethod::GET)]
class ListWorkFolderLinksRequestHandler extends WorkFolderLinksApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderLinkRepositoryInterface $links,
        private WorkFolderLinkResolver $resolver
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_READ);
        $pagination = CollectionCursorPagination::fromParams($request->getQueryParams());
        $links = $this->links
            ->filterByFolder($folder)
            ->filterFolderLevel()
            ->setMaxResults(new MaxResults($pagination->fetchLimit()));
        $page = $pagination->page($links->recentFirst());

        $res = new ListResource(meta: $page['meta']);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        foreach ($page['items'] as $link) {
            $res->pushData(new WorkFolderLinkResource(
                $link,
                $this->resolver->resolve($link, $user)
            ));
        }

        return new JsonResponse($res);
    }
}
