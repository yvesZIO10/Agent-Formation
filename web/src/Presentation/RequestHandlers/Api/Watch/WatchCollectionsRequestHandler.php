<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Watch;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Services\WatchCollectionResponder;
use Presentation\Services\WatchCollectionSelector;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Watch\Application\Services\WatchFeatureGate;
use User\Domain\Entities\UserEntity;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:watch_id]/runs', method: RequestMethod::GET)]
#[Route(path: '/[uuid:watch_id]/signals', method: RequestMethod::GET)]
#[Route(path: '/[uuid:watch_id]/documents', method: RequestMethod::GET)]
#[Route(path: '/[uuid:watch_id]/alerts', method: RequestMethod::GET)]
#[Route(path: '/[uuid:watch_id]/digests', method: RequestMethod::GET)]
final class WatchCollectionsRequestHandler extends WatchesApi implements RequestHandlerInterface
{
    public function __construct(
        private WatchFeatureGate $feature,
        private WatchRepositoryInterface $watches,
        private WatchCollectionSelector $collections,
        private WatchCollectionResponder $responses,
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->feature->assertEnabled($request->getAttribute(WorkspaceEntity::class));
        $watch = $this->findWatch($request, $this->watches, Permission::WORK_FOLDER_READ);
        $path = rtrim($request->getUri()->getPath(), '/');
        $user = $request->getAttribute(UserEntity::class);
        $selection = $this->collections->select(
            $watch,
            $path,
            $request->getQueryParams(),
            $user instanceof UserEntity ? $user : null,
        );

        return $this->responses->respond(
            $selection,
            $this->pagination($request),
        );
    }
}
