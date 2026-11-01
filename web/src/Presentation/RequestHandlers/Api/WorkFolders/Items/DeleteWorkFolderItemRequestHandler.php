<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Items;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Exceptions\WorkFolderItemNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderItemRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/[uuid:id]', method: RequestMethod::DELETE)]
class DeleteWorkFolderItemRequestHandler extends WorkFolderItemsApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderItemRepositoryInterface $items
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);

        try {
            $item = $this->items->ofId(new Id((string) $request->getAttribute('id')));
        } catch (WorkFolderItemNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        if (!$item->getFolder()->getId()->equals($folder->getId())) {
            throw new NotFoundException(param: 'id');
        }

        $this->items->remove($item)->flush();

        return new JsonResponse(['deleted' => true]);
    }
}
