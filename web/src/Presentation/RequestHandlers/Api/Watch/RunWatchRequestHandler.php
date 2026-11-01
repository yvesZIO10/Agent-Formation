<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Watch;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\WatchRunResource;
use Presentation\Response\JsonResponse;
use Presentation\Services\WatchCommandExecutor;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Watch\Application\CommandHandlers\RunWatchCommandHandler;
use Watch\Application\Commands\RunWatchCommand;
use Watch\Application\Services\WatchFeatureGate;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:watch_id]/run', method: RequestMethod::POST)]
final class RunWatchRequestHandler extends WatchesApi implements RequestHandlerInterface
{
    public function __construct(
        private WatchFeatureGate $feature,
        private WatchRepositoryInterface $watches,
        private RunWatchCommandHandler $run,
        private WatchCommandExecutor $commands,
    ) {
    }
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->feature->assertEnabled($request->getAttribute(WorkspaceEntity::class));
        $watch = $this->findWatch($request, $this->watches, Permission::WORK_FOLDER_EDIT);
        $idempotencyKey = trim($request->getHeaderLine('Idempotency-Key')) ?: null;
        $run = $this->commands->run(
            fn () => $this->run->handle(new RunWatchCommand(
                $watch,
                idempotencyKey: $idempotencyKey,
            )),
        );
        return new JsonResponse(new WatchRunResource($run), StatusCode::ACCEPTED);
    }
}
