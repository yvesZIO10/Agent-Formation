<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Watch;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Services\WatchItemUpdater;
use Presentation\Services\WatchResponseFactory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Watch\Application\Services\WatchFeatureGate;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:watch_id]', method: RequestMethod::GET)]
#[Route(path: '/[uuid:watch_id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:watch_id]', method: RequestMethod::DELETE)]
final class WatchItemRequestHandler extends WatchesApi implements RequestHandlerInterface
{
    public function __construct(
        private WatchFeatureGate $feature,
        private WatchRepositoryInterface $watches,
        private WatchItemUpdater $updater,
        private WatchResponseFactory $responses,
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->feature->assertEnabled($request->getAttribute(WorkspaceEntity::class));
        $method = strtoupper($request->getMethod());
        $permission = $method === 'GET' ? Permission::WORK_FOLDER_READ : Permission::WORK_FOLDER_EDIT;
        $watch = $this->findWatch($request, $this->watches, $permission);
        if ($method === 'GET') {
            return $this->responses->item($watch);
        }
        if ($method === 'DELETE') {
            $watch->archive();
            $this->watches->flush();
            return $this->responses->archived();
        }

        $watch = $this->updater->update($request, $watch);
        return $this->responses->item($watch);
    }
}
