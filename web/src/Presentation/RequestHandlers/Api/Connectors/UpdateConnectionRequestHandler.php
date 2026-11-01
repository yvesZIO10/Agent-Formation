<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Mcp\Application\Commands\UpdateConnectionCommand;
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
 * Change the member's own connection: switch it off for chats without
 * disconnecting, or change their request header values. A blank value
 * keeps the one saved.
 */
#[Route(path: '/[uuid:id]/connection', method: RequestMethod::PATCH)]
class UpdateConnectionRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private ConnectorAccessControl $ac,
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
        $connection = $this->ac->ownConnection($request->getAttribute('id'), $ws, $user);

        $this->validator->validateRequest($request, [
            'status' => 'integer|in:0,1',
            'headers' => 'nullable|array',
        ]);

        $payload = (object) $request->getParsedBody();
        $cmd = new UpdateConnectionCommand($connection);

        if (property_exists($payload, 'status')) {
            $cmd->setStatus((int) $payload->status);
        }

        if (property_exists($payload, 'headers') && $payload->headers !== null) {
            $cmd->setHeaders(json_decode(json_encode($payload->headers), true) ?: []);
        }

        try {
            $this->dispatcher->dispatch($cmd);
        } catch (CryptoException $th) {
            throw new UnprocessableEntityException('Connector secrets cannot be stored: the encryption key is missing or invalid.', previous: $th);
        }

        return new JsonResponse(
            $this->presenter->present($connection->getConnector(), $ws, $user, true, $connection)
        );
    }
}
