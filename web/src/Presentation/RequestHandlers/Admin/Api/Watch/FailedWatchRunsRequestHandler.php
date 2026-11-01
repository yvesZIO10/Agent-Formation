<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Watch;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\WatchRunResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Presentation\Services\WatchCommandExecutor;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Watch\Application\Services\WatchFailedRunService;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;

#[Route(path: '/failed-runs', method: RequestMethod::GET)]
#[Route(path: '/failed-runs/[uuid:run_id]/retry', method: RequestMethod::POST)]
final class FailedWatchRunsRequestHandler extends WatchOperationsApi implements RequestHandlerInterface
{
    public function __construct(
        private WatchRunRepositoryInterface $runs,
        private WatchFailedRunService $failedRuns,
        private WatchCommandExecutor $commands,
    ) {
    }
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (strtoupper($request->getMethod()) === 'GET') {
            $resource = new ListResource();
            foreach ($this->runs->failedOrPartial(100) as $run) {
                $resource->pushData(new WatchRunResource($run));
            }
            return new JsonResponse($resource);
        }
        $run = $this->runs->find(new Id((string) $request->getAttribute('run_id')));
        if (!$run instanceof WatchRunEntity) {
            throw new NotFoundException(param: 'run_id');
        }
        $retried = $this->commands->retry(
            fn () => $this->failedRuns->retry($run),
        );
        return new JsonResponse(
            new WatchRunResource($retried),
            StatusCode::ACCEPTED,
        );
    }
}
