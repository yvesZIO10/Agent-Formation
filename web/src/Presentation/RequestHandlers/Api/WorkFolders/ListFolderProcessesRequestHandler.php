<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessRuns;
use Presentation\Services\ProcessTemplates;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

/** The « Processes » tab of a folder (trou n°13): its runs, and the processes one can launch on it. */
#[Route(path: '/[uuid:id]/processes', method: RequestMethod::GET)]
final class ListFolderProcessesRequestHandler extends WorkFolderTrackingApi implements RequestHandlerInterface
{
    use FindsWorkFolder;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private ProcessRuns $runs,
        private ProcessTemplates $templates,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'id', Permission::WORK_FOLDER_READ);
        $processes = array_map(
            static fn (array $process): array => [
                'id' => $process['id'], 'name' => $process['name'], 'description' => $process['description'],
            ],
            $this->templates->all((string) $folder->getWorkspace()->getId()),
        );

        $viewer = (string) $request->getAttribute(UserEntity::class)->getId();

        return new JsonResponse(['runs' => $this->runs->ofFolder($folder), 'processes' => $processes, 'me' => $viewer]);
    }
}
