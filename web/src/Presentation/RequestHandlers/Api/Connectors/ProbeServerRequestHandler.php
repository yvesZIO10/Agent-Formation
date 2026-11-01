<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Easy\Router\Priority;
use Mcp\Application\Commands\ProbeServerCommand;
use Mcp\Infrastructure\Sync\ProbeReport;
use Presentation\AccessControls\ConnectorAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\RateLimiter;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Check a server before adding it. Rate-limited: it makes this server
 * fetch an address the user typed in, which must not become a way to scan
 * the internet on someone else's behalf. Only public addresses are ever
 * contacted, through the guarded client.
 */
#[Route(path: '/probe', method: RequestMethod::POST, priority: Priority::HIGH)]
class ProbeServerRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    private const MAX_PER_MINUTE = 10;

    public function __construct(
        private ConnectorAccessControl $ac,
        private Validator $validator,
        private Dispatcher $dispatcher,
        private RateLimiter $limiter,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $ws */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $this->ac->denyUnlessAvailable($ws);

        $this->validator->validateRequest($request, [
            'server_url' => 'required|string|max:2048',
        ]);

        if (!$this->limiter->attempt('mcp_probe:' . $user->getId()->getValue(), self::MAX_PER_MINUTE, 60)) {
            throw new HttpException(
                'Too many checks. Wait a minute and try again.',
                StatusCode::TOO_MANY_REQUESTS
            );
        }

        $payload = (object) $request->getParsedBody();

        /** @var ProbeReport $report */
        $report = $this->dispatcher->dispatch(new ProbeServerCommand((string) $payload->server_url));

        return new JsonResponse($report);
    }
}
