<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Contacts;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\CollectionCursorPagination;
use Presentation\Resources\Api\WorkFolderContactResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use WorkFolder\Domain\Repositories\WorkFolderContactRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/', method: RequestMethod::GET)]
class ListWorkFolderContactsRequestHandler extends WorkFolderContactsApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderContactRepositoryInterface $contacts
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_READ);
        $pagination = CollectionCursorPagination::fromParams($request->getQueryParams());
        $contacts = $this->contacts
            ->filterByFolder($folder)
            ->setMaxResults(new MaxResults($pagination->fetchLimit()));
        $page = $pagination->page($contacts->recentFirst());

        $res = new ListResource(meta: $page['meta']);
        foreach ($page['items'] as $contact) {
            $res->pushData(new WorkFolderContactResource($contact));
        }

        return new JsonResponse($res);
    }
}
