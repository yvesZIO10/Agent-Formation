<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Watch;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Services\WorkFolderWatchCreator;
use Presentation\Services\WatchResponseFactory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Watch\Application\Services\WatchFeatureGate;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/', method: RequestMethod::GET)]
#[Route(path: '/', method: RequestMethod::POST)]
final class WorkFolderWatchesRequestHandler extends WorkFolderWatchesApi implements RequestHandlerInterface
{
    public function __construct(
        private WatchFeatureGate $feature,
        private WorkFolderRepositoryInterface $folders,
        private WatchRepositoryInterface $watches,
        private WorkFolderWatchCreator $creator,
        private WatchResponseFactory $responses,
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->feature->assertEnabled($request->getAttribute(WorkspaceEntity::class));
        return strtoupper($request->getMethod()) === 'POST' ? $this->create($request) : $this->list($request);
    }

    private function list(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_READ);
        $page = $this->pagination($request);
        $repository = $this->watches->filterByFolder($folder);
        $total = $repository->count();
        return $this->responses->collection(
            $repository->slice($page['offset'], $page['limit']),
            $page,
            $total,
        );
    }

    private function create(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);
        $user = $request->getAttribute(UserEntity::class);
        if (!$user instanceof UserEntity) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
        $watch = $this->creator->create($request, $folder, $user);
        return $this->responses->item($watch, StatusCode::CREATED);
    }
}
