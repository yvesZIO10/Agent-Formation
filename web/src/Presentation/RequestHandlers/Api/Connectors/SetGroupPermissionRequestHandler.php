<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Mcp\Application\Commands\SetGroupPermissionCommand;
use Presentation\AccessControls\ConnectorAccessControl;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Set one permission for every usable tool in a group.
 */
#[Route(path: '/[uuid:id]/groups/[read_only|write|other:group]', method: RequestMethod::PATCH)]
class SetGroupPermissionRequestHandler extends ConnectorsApi implements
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
            'permission' => 'required|string|in:always,ask,never',
        ]);

        $payload = (object) $request->getParsedBody();

        $this->dispatcher->dispatch(new SetGroupPermissionCommand(
            $connection,
            (string) $request->getAttribute('group'),
            (string) $payload->permission
        ));

        return new JsonResponse(
            $this->presenter->present($connection->getConnector(), $ws, $user, true, $connection)
        );
    }
}
