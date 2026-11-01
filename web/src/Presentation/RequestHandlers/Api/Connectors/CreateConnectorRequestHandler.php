<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Mcp\Application\Commands\CreateConnectorCommand;
use Mcp\Application\Services\ConnectorPolicy;
use Mcp\Domain\Entities\ConnectorEntity;
use Presentation\AccessControls\ConnectorAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\UnprocessableEntityException;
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
 * Add a server to the workspace by its address. Any member may, as far as
 * the plan's custom connector cap allows.
 */
#[Route(path: '/', method: RequestMethod::POST)]
class CreateConnectorRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    use CustomConnectorPayload;

    public function __construct(
        private ConnectorAccessControl $ac,
        private ConnectorPolicy $policy,
        private Validator $validator,
        private Dispatcher $dispatcher,
        private ConnectorPresenter $presenter,
        private ConnectorAgents $agents,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $ws */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $this->ac->denyUnlessAvailable($ws);

        if (!$this->policy->canAddCustom($ws)) {
            throw new HttpException(
                'Your workspace cannot add more custom connectors on its current plan.',
                StatusCode::FORBIDDEN
            );
        }

        $this->validator->validateRequest($request, [
            'name' => 'required|string|max:64',
            'server_url' => 'required|string|max:2048',
        ] + self::RULES);

        $payload = (object) $request->getParsedBody();

        $cmd = new CreateConnectorCommand((string) $payload->name, (string) $payload->server_url);
        $cmd->setWorkspace($ws)->setUser($user);
        $this->apply($cmd, $payload);
        if (($shared = $this->sharedHeaders($payload)) !== null) {
            $cmd->setSharedHeaders($shared);
        }

        try {
            /** @var ConnectorEntity $connector */
            $connector = $this->dispatcher->dispatch($cmd);
        } catch (CryptoException $th) {
            throw new UnprocessableEntityException('Connector secrets cannot be stored: the encryption key is missing or invalid.', previous: $th);
        }

        if (property_exists($payload, 'agent_ids')) {
            $connector->setAgentIds($this->agents->keep($ws, $payload->agent_ids));
        }

        return new JsonResponse(
            $this->presenter->present($connector, $ws, $user, connection: null),
            StatusCode::CREATED
        );
    }
}
