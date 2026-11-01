<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Ai\Infrastructure\Services\Tools\CallException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Mcp\Infrastructure\Tools\ToolRunner;
use Presentation\AccessControls\ConnectorAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\RateLimiter;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A connector interface reading a resource from its own server.
 */
#[Route(path: '/views/[uuid:id]/resources', method: RequestMethod::POST)]
class ReadViewResourceRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    private const MAX_PER_MINUTE = 60;

    public function __construct(
        private ConnectorAccessControl $ac,
        private ToolRunner $runner,
        private RateLimiter $limiter,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $ws */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $view = $this->ac->view($request->getAttribute('id'), $ws, $user);
        $uri = ViewPayload::of($request)['uri'] ?? null;

        if (!is_string($uri) || $uri === '' || strlen($uri) > 2048) {
            throw new HttpException('A resource address is required.', param: 'uri');
        }

        if (!$this->limiter->attempt('mcp_view_read:' . $user->getId()->getValue(), self::MAX_PER_MINUTE, 60)) {
            throw new HttpException(
                'Too many requests from this interface. Wait a minute and try again.',
                StatusCode::TOO_MANY_REQUESTS
            );
        }

        try {
            $result = $this->runner->readResource($view->getConnection(), $uri);
        } catch (CallException $th) {
            throw new HttpException('The connector could not load this interface.', StatusCode::BAD_GATEWAY, previous: $th);
        }

        return new JsonResponse((object) $result);
    }
}
