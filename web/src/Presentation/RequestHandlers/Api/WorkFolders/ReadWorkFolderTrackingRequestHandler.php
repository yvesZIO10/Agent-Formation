<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Services\FolderTracking;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

/** The « Tracking » tab of a team or a client (trou n°10): only what the viewer can read below it. */
#[Route(path: '/[uuid:id]/tracking', method: RequestMethod::GET)]
final class ReadWorkFolderTrackingRequestHandler extends WorkFolderTrackingApi implements RequestHandlerInterface
{
    use FindsWorkFolder;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private FolderTracking $tracking,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'id', Permission::WORK_FOLDER_READ);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        return new JsonResponse($this->tracking->build($folder, $user));
    }
}
