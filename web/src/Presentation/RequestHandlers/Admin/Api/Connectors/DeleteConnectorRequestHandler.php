<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Mcp\Application\Commands\DeleteConnectorCommand;
use Mcp\Domain\Exceptions\ConnectorNotFoundException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

/**
 * Delete a connector, and with it every user's connection to it.
 */
#[Route(path: '/[uuid:id]', method: RequestMethod::DELETE)]
class DeleteConnectorRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $this->dispatcher->dispatch(new DeleteConnectorCommand($request->getAttribute('id')));
        } catch (ConnectorNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        return new EmptyResponse();
    }
}
