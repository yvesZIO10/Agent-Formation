<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\PlanSnapshots;

use Billing\Application\Commands\ReadPlanSnapshotCommand;
use Billing\Domain\Exceptions\PlanSnapshotNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Admin\Api\PlanSnapshotResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

/** The copy of a plan a subscription keeps, for the screen of the administration. */
#[Route(path: '/[uuid:id]', method: RequestMethod::GET)]
class ReadSnapshotRequestHandler extends SnapshotApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $snapshot = $this->dispatcher->dispatch(new ReadPlanSnapshotCommand($request->getAttribute('id')));
        } catch (PlanSnapshotNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        return new JsonResponse(new PlanSnapshotResource($snapshot));
    }
}
