<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Mcp\Application\Commands\SetToolPermissionCommand;
use Mcp\Domain\Entities\ToolEntity;
use Mcp\Domain\Exceptions\ToolNotFoundException;
use Presentation\AccessControls\ConnectorAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\ConnectorToolResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Set when the assistant may use one of the member's connector tools.
 */
#[Route(path: '/[uuid:id]/tools/[:key]', method: RequestMethod::PATCH)]
class SetToolPermissionRequestHandler extends ConnectorsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private ConnectorAccessControl $ac,
        private Validator $validator,
        private Dispatcher $dispatcher,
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

        try {
            /** @var ToolEntity $tool */
            $tool = $this->dispatcher->dispatch(new SetToolPermissionCommand(
                $connection,
                (string) $request->getAttribute('key'),
                (string) $payload->permission
            ));
        } catch (ToolNotFoundException $th) {
            throw new NotFoundException(param: 'key', previous: $th);
        }

        return new JsonResponse(new ConnectorToolResource($tool));
    }
}
