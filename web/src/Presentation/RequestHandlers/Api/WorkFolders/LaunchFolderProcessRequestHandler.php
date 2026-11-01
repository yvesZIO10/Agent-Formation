<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessRuns;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

/** Launches a process on the folder: any member who can work in it (Yves, 24/10). */
#[Route(path: '/[uuid:id]/processes', method: RequestMethod::POST)]
final class LaunchFolderProcessRequestHandler extends WorkFolderTrackingApi implements RequestHandlerInterface
{
    use FindsWorkFolder;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private ProcessRuns $runs,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'id', Permission::WORK_FOLDER_EDIT);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $processId = (string) (((array) $request->getParsedBody())['process_id'] ?? '');
        $run = $this->runs->launch($processId, $folder, $user);

        return new JsonResponse($this->runs->view($run), StatusCode::CREATED);
    }
}
