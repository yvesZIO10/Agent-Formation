<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\WebMonitors;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Watch\Application\Migration\LegacyWebMonitorFacade;

#[Route(path: '/', method: RequestMethod::GET)]
final class ListWorkFolderWebMonitorsRequestHandler extends WorkFolderWebMonitorsApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private LegacyWebMonitorFacade $facade,
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_READ);
        $res = new ListResource();

        foreach ($this->facade->forFolder($folder) as $watch) {
            $res->pushData($this->facade->payload($watch));
        }

        return new JsonResponse($res);
    }
}
