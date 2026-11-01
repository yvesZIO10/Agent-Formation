<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Mcp\Application\Commands\DeleteConnectionCommand;
use Presentation\AccessControls\ConnectorAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Disconnect the member: their saved sign-in, header values and tool
 * permissions are deleted. Conversations that used its tools keep their
 * history.
 */
#[Route(path: '/[uuid:id]/connection', method: RequestMethod::DELETE)]
class DisconnectRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private ConnectorAccessControl $ac,
        private Dispatcher $dispatcher,
        private ConnectorPresenter $presenter,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $ws */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $this->ac->denyUnlessAvailable($ws);
        $connection = $this->ac->ownConnection($request->getAttribute('id'), $ws, $user);
        $connector = $connection->getConnector();

        $this->dispatcher->dispatch(new DeleteConnectionCommand($connection));

        return new JsonResponse($this->presenter->present($connector, $ws, $user, connection: null));
    }
}
