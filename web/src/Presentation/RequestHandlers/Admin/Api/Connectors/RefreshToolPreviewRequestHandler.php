<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Mcp\Application\Commands\ReadConnectorCommand;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Exceptions\ConnectorNotFoundException;
use Mcp\Infrastructure\Sync\ToolPreviewer;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Admin\Api\ConnectorResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

/**
 * Read a connector's tool preview from its server again. A server that
 * lists its tools only after sign-in keeps the preview it has.
 */
#[Route(path: '/[uuid:id]/tool-preview', method: RequestMethod::POST)]
class RefreshToolPreviewRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private ToolPreviewer $previewer,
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

        $this->previewer->refresh($connector);

        return new JsonResponse(new ConnectorResource($connector, ['workspace']));
    }
}
