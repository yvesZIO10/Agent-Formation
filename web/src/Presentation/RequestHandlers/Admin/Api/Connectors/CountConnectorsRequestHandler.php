<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Easy\Router\Priority;
use Mcp\Application\Commands\CountConnectorsCommand;
use Mcp\Domain\ValueObjects\ConnectorScope;
use Presentation\Resources\CountResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

#[Route(path: '/count', method: RequestMethod::GET, priority: Priority::HIGH)]
class CountConnectorsRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $params = (object) $request->getQueryParams();
        $cmd = new CountConnectorsCommand();

        if (property_exists($params, 'scope') && ConnectorScope::tryFrom((string) $params->scope)) {
            $cmd->setScope((string) $params->scope);
        }

        if (property_exists($params, 'status') && $params->status !== '') {
            $cmd->setStatus((int) $params->status);
        }

        if (property_exists($params, 'workspace') && $params->workspace) {
            $cmd->setWorkspace((string) $params->workspace);
        }

        if (property_exists($params, 'category') && $params->category) {
            $cmd->setCategory((string) $params->category);
        }

        if (property_exists($params, 'query') && $params->query) {
            $cmd->query = (string) $params->query;
        }

        return new JsonResponse(new CountResource($this->dispatcher->dispatch($cmd)));
    }
}
