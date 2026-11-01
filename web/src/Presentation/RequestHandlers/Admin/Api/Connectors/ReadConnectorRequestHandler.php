<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Mcp\Application\Commands\ReadConnectorCommand;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Exceptions\ConnectorNotFoundException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Admin\Api\ConnectorResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

#[Route(path: '/[uuid:id]', method: RequestMethod::GET)]
class ReadConnectorRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            /** @var ConnectorEntity $connector */
            $connector = $this->dispatcher->dispatch(
                new ReadConnectorCommand($request->getAttribute('id'))
            );
        } catch (ConnectorNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        return new JsonResponse(new ConnectorResource($connector, ['workspace']));
    }
}
