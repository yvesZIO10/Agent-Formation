<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Works;

use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\WorkFolderWorkResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderWorkRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderWorkState;

class ListWorkFolderWorksRequestHandler extends WorkFolderWorksApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderWorkRepositoryInterface $works
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_READ);
        $params = (object) $request->getQueryParams();
        $works = $this->works->filterByFolder($folder);

        if (property_exists($params, 'state') && $params->state) {
            $works = $works->filterByState(WorkFolderWorkState::from($params->state));
        }

        if (property_exists($params, 'limit')) {
            $works = $works->setMaxResults(new MaxResults(max(1, (int) $params->limit)));
        }

        $res = new ListResource();
        foreach ($works->dueFirst() as $work) {
            $res->pushData(new WorkFolderWorkResource($work));
        }

        return new JsonResponse($res);
    }
}
