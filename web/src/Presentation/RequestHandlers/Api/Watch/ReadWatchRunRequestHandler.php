<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Watch;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\WatchRunResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Watch\Application\Services\WatchFeatureGate;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:run_id]', method: RequestMethod::GET)]
final class ReadWatchRunRequestHandler extends WatchRunsApi implements RequestHandlerInterface
{
    public function __construct(private WatchFeatureGate $feature, private WatchRunRepositoryInterface $runs)
    {
    }
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->feature->assertEnabled($request->getAttribute(WorkspaceEntity::class));
        $run = $this->findRun($request, $this->runs, Permission::WORK_FOLDER_READ);
        return new JsonResponse(new WatchRunResource($run));
    }
}
