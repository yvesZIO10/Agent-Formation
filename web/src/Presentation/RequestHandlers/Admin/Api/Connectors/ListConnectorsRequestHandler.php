<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Iterator;
use Mcp\Application\Commands\ListConnectorsCommand;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Exceptions\ConnectorNotFoundException;
use Mcp\Domain\ValueObjects\ConnectorScope;
use Presentation\Resources\Admin\Api\ConnectorResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;

#[Route(path: '/', method: RequestMethod::GET)]
class ListConnectorsRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher
    ) {}

    /**
     * @throws ValidationException
     * @throws NoHandlerFoundException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $cmd = new ListConnectorsCommand();
        $params = (object) $request->getQueryParams();

        if (property_exists($params, 'scope') && ConnectorScope::tryFrom((string) $params->scope)) {
            $cmd->setScope((string) $params->scope);
        }

        if (property_exists($params, 'workspace') && $params->workspace) {
            $cmd->setWorkspace((string) $params->workspace);
        }

        if (property_exists($params, 'status') && $params->status !== '') {
            $cmd->setStatus((int) $params->status);
        }

        if (property_exists($params, 'category') && $params->category) {
            $cmd->setCategory((string) $params->category);
        }

        if (property_exists($params, 'query') && $params->query) {
            $cmd->query = (string) $params->query;
        }

        if (property_exists($params, 'starting_after') && $params->starting_after) {
            $cmd->setCursor($params->starting_after, 'starting_after');
        } elseif (property_exists($params, 'ending_before') && $params->ending_before) {
            $cmd->setCursor($params->ending_before, 'ending_before');
        }

        if (property_exists($params, 'limit')) {
            $cmd->setLimit((int) $params->limit);
        }

        try {
            /** @var Iterator<int,ConnectorEntity> $connectors */
            $connectors = $this->dispatcher->dispatch($cmd);
        } catch (ConnectorNotFoundException $th) {
            throw new ValidationException(
                'Invalid cursor',
                property_exists($params, 'starting_after')
                    ? 'starting_after'
                    : 'ending_before',
                previous: $th
            );
        }

        $res = new ListResource();

        foreach ($connectors as $connector) {
            $res->pushData(new ConnectorResource($connector));
        }

        return new JsonResponse($res);
    }
}
