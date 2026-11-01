<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\ConnectorAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A connector with the member's connection and its tools.
 */
#[Route(path: '/[uuid:id]', method: RequestMethod::GET)]
class ReadConnectorRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private ConnectorAccessControl $ac,
        private ConnectorPresenter $presenter,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $ws */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $this->ac->denyUnlessAvailable($ws);
        $connector = $this->ac->connector($request->getAttribute('id'), $ws, $user);

        return new JsonResponse($this->presenter->present($connector, $ws, $user, true));
    }
}
