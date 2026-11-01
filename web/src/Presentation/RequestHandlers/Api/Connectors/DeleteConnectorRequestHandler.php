<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Mcp\Application\Commands\DeleteConnectorCommand;
use Presentation\AccessControls\ConnectorAccessControl;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Remove a server the workspace added, with every member's connection to
 * it.
 */
#[Route(path: '/[uuid:id]', method: RequestMethod::DELETE)]
class DeleteConnectorRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private ConnectorAccessControl $ac,
        private Dispatcher $dispatcher,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $ws */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $this->ac->denyUnlessAvailable($ws);
        $connector = $this->ac->connector($request->getAttribute('id'), $ws, $user);
        $this->ac->denyUnlessCanManage($connector, $ws, $user);

        $this->dispatcher->dispatch(new DeleteConnectorCommand($connector->getId()));

        return new EmptyResponse();
    }
}
