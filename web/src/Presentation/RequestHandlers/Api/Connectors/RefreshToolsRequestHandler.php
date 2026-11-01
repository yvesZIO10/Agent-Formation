<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Mcp\Application\Commands\SyncConnectionCommand;
use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;
use Mcp\Infrastructure\Sync\Exceptions\SyncFailedException;
use Presentation\AccessControls\ConnectorAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\RateLimiter;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * List the server's tools again, now. Permissions of tools the server
 * still has are kept; new tools start at "needs approval".
 */
#[Route(path: '/[uuid:id]/refresh', method: RequestMethod::POST)]
class RefreshToolsRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    use ConnectionFailures;

    private const MAX_PER_MINUTE = 6;

    public function __construct(
        private ConnectorAccessControl $ac,
        private Dispatcher $dispatcher,
        private ConnectorPresenter $presenter,
        private RateLimiter $limiter,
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

        if (!$this->limiter->attempt('mcp_refresh:' . $user->getId()->getValue(), self::MAX_PER_MINUTE, 60)) {
            throw new HttpException(
                'Too many refreshes. Wait a minute and try again.',
                StatusCode::TOO_MANY_REQUESTS
            );
        }

        try {
            $this->dispatcher->dispatch(new SyncConnectionCommand($connection));
        } catch (OAuthException | SyncFailedException $th) {
            $this->refuse($th, $connector);
        }

        return new JsonResponse($this->presenter->present($connector, $ws, $user, true, $connection));
    }
}
