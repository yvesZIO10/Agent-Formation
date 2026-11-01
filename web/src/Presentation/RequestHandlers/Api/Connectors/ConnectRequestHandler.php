<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Mcp\Application\Commands\ConnectCommand;
use Mcp\Application\Commands\CreateConnectionCommand;
use Mcp\Application\ConnectResult;
use Mcp\Application\Services\ConnectorPolicy;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Exceptions\ConnectorDisabledException;
use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;
use Mcp\Infrastructure\Sync\Exceptions\SyncFailedException;
use Presentation\AccessControls\ConnectorAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Crypto\Exceptions\CryptoException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Connect the member to a connector: save any request header values they
 * entered, then list the server's tools -- or, when the server needs a
 * sign-in first, return the address to send them to. Also how a member
 * signs in again, or retries a connection that failed.
 */
#[Route(path: '/[uuid:id]/connect', method: RequestMethod::POST)]
class ConnectRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    use ConnectionFailures;

    public function __construct(
        private ConnectorAccessControl $ac,
        private ConnectorPolicy $policy,
        private Validator $validator,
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
        $connector = $this->ac->connector($request->getAttribute('id'), $ws, $user);

        if (!$this->policy->allows($ws, $connector)) {
            throw new HttpException(
                'This connector is not available to your workspace.',
                StatusCode::FORBIDDEN
            );
        }

        $this->validator->validateRequest($request, [
            'headers' => 'nullable|array',
        ]);

        $payload = (object) ($request->getParsedBody() ?: []);
        $cmd = new CreateConnectionCommand($connector, $ws, $user);

        // Always checked when the connector declares headers, so a required
        // one without a value is refused here rather than by the server.
        if (!$connector->getHeaderSpecs()->isEmpty()) {
            $cmd->setHeaders(
                property_exists($payload, 'headers') && $payload->headers
                    ? json_decode(json_encode($payload->headers), true)
                    : []
            );
        }

        try {
            /** @var ConnectionEntity $connection */
            $connection = $this->dispatcher->dispatch($cmd);

            /** @var ConnectResult $result */
            $result = $this->dispatcher->dispatch(new ConnectCommand($connection));
        } catch (ConnectorDisabledException | OAuthException | SyncFailedException | CryptoException $th) {
            $this->refuse($th, $connector);
        }

        return new JsonResponse([
            'authorization_url' => $result->authorizationUrl,
            'connector' => $this->presenter->present($connector, $ws, $user, true, $result->connection),
        ]);
    }
}
