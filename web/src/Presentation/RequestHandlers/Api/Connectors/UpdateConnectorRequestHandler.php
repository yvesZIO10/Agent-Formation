<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Mcp\Application\Commands\UpdateConnectorCommand;
use Mcp\Domain\Entities\ConnectorEntity;
use Presentation\AccessControls\ConnectorAccessControl;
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
 * Change a server the workspace added. Changing its address signs every
 * member out of it: their tokens were issued for the old one.
 */
#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateConnectorRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    use CustomConnectorPayload;

    public function __construct(
        private ConnectorAccessControl $ac,
        private Validator $validator,
        private Dispatcher $dispatcher,
        private ConnectorPresenter $presenter,
        private ConnectorAgents $agents,
        private \Mcp\Application\Services\ConnectorSecrets $secrets,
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

        $this->validator->validateRequest($request, self::RULES);
        $payload = (object) $request->getParsedBody();

        $cmd = new UpdateConnectorCommand($connector);
        $this->apply($cmd, $payload);

        // A new server address clears the workspace's saved values (they were
        // given for the old server): only what is typed now goes with it.
        $moved = property_exists($payload, 'server_url')
            && (string) $payload->server_url !== (string) $connector->getServerUrl()->value;
        $shared = $this->sharedHeaders($payload, $moved ? [] : $this->secrets->reveal($connector)['shared_headers']);
        if ($shared !== null && !$moved) {
            $cmd->setSharedHeaders($shared);
        }

        try {
            /** @var ConnectorEntity $connector */
            $connector = $this->dispatcher->dispatch($cmd);
        } catch (CryptoException $th) {
            throw new UnprocessableEntityException('Connector secrets cannot be stored: the encryption key is missing or invalid.', previous: $th);
        }

        if ($moved && $shared) {
            $this->secrets->setSharedHeaders($connector, $shared);
        }

        if (property_exists($payload, 'agent_ids')) {
            $connector->setAgentIds($this->agents->keep($ws, $payload->agent_ids));
        }

        return new JsonResponse($this->presenter->present($connector, $ws, $user, true));
    }
}
