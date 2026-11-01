<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Ai\Infrastructure\Services\Tools\CallException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Mcp\Domain\ValueObjects\Permission;
use Mcp\Infrastructure\Tools\ToolRunner;
use Presentation\AccessControls\ConnectorAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\RateLimiter;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A connector interface calling one of its own server's tools.
 *
 * Only tools of the connection that drew the interface, and only those the
 * server lets its interface call. The member's permission applies: "never"
 * is refused, and "ask" is answered with 409 until the member has confirmed
 * the call in the chat. Tools only the interface may call run without
 * asking -- there is no permission to set for them.
 *
 * "confirmed" can be taken at its word: only the chat itself can send it.
 * The interface runs in a sandbox with no access to this site -- it cannot
 * send the member's cookies here, and its CSP blocks this origin.
 */
#[Route(path: '/views/[uuid:id]/tools', method: RequestMethod::POST)]
class CallViewToolRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    private const MAX_PER_MINUTE = 60;

    public function __construct(
        private ConnectorAccessControl $ac,
        private ToolRunner $runner,
        private RateLimiter $limiter,
        private LoggerInterface $logger,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $ws */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $view = $this->ac->view($request->getAttribute('id'), $ws, $user);
        $payload = ViewPayload::of($request);
        $name = $payload['name'] ?? null;
        $arguments = $payload['arguments'] ?? [];

        if (!is_string($name) || !is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
            throw new HttpException('A tool name and an arguments object are required.');
        }

        $tool = null;

        foreach ($view->getConnection()->getTools() as $candidate) {
            if ($candidate->getRemoteName()->value === $name) {
                $tool = $candidate;
                break;
            }
        }

        if ($tool === null || !$tool->isCallableFromInterface()) {
            throw new NotFoundException('The interface cannot call this tool.', 'name');
        }

        if ($tool->getVisibility()->isModelVisible()) {
            if ($tool->getPermission() === Permission::NEVER) {
                throw new HttpException('You do not allow this tool.', StatusCode::FORBIDDEN);
            }

            if ($tool->getPermission() === Permission::ASK && ($payload['confirmed'] ?? false) !== true) {
                return new JsonResponse([
                    'needs_approval' => true,
                    'tool' => ['name' => $tool->getRemoteName(), 'title' => $tool->getLabel()],
                ], StatusCode::CONFLICT);
            }
        }

        if (!$this->limiter->attempt('mcp_view_call:' . $user->getId()->getValue(), self::MAX_PER_MINUTE, 60)) {
            throw new HttpException(
                'Too many calls from this interface. Wait a minute and try again.',
                StatusCode::TOO_MANY_REQUESTS
            );
        }

        // Every call an interface makes is recorded, as the protocol asks.
        $this->logger->info('Connector interface called a tool', [
            'view' => (string) $view->getId()->getValue(),
            'connection' => (string) $view->getConnection()->getId()->getValue(),
            'tool' => $tool->getRemoteName()->value,
            'confirmed' => ($payload['confirmed'] ?? false) === true,
        ]);

        try {
            $result = $this->runner->call($tool, $arguments);
        } catch (CallException $th) {
            // The server's own words stay in the log (ApiErrorSanitizationTest).
            $this->logger->warning('Connector interface tool call failed', [
                'tool' => $tool->getRemoteName()->value,
                'error' => $th->getMessage(),
            ]);

            throw new HttpException('The connector could not run this tool.', StatusCode::BAD_GATEWAY, previous: $th);
        }

        return new JsonResponse((object) $result);
    }
}
