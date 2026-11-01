<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Links;

use Access\Application\Services\WorkFolderLinkAccessService;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Exceptions\WorkFolderLinkNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/[uuid:id]', method: RequestMethod::DELETE)]
class DeleteWorkFolderLinkRequestHandler extends WorkFolderLinksApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderLinkRepositoryInterface $links,
        private ?WorkFolderLinkAccessService $linkAccess = null,
        private ?EntityManagerInterface $em = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);

        try {
            $link = $this->links->ofId(new Id((string) $request->getAttribute('id')));
        } catch (WorkFolderLinkNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        if (!$link->getFolder()->getId()->equals($folder->getId())) {
            throw new NotFoundException(param: 'id');
        }

        $remove = function () use ($link): void {
            $this->linkAccess?->remove($link);
            $this->links->remove($link)->flush();
        };
        if ($this->em !== null && $this->linkAccess !== null) {
            $this->em->getConnection()->transactional(static function () use ($remove): void {
                $remove();
            });
        } else {
            $remove();
        }

        return new JsonResponse(['deleted' => true]);
    }
}
