<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Admin\Api\WorkspaceResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Workspace\Application\Commands\ReadWorkspaceCommand;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;

/** One company for the screen of the administration, with its owner and subscription. */
#[Route(path: '/[uuid:id]', method: RequestMethod::GET)]
class ReadWorkspaceRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $ws = $this->dispatcher->dispatch(new ReadWorkspaceCommand($request->getAttribute('id')));
        } catch (WorkspaceNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        return new JsonResponse(new WorkspaceResource($ws, ['user', 'subscription.order']));
    }
}
