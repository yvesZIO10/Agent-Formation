<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Administration\MicrosoftTenantAdministrationService;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[Route(path: '/connections/[uuid:connection_id]', method: RequestMethod::DELETE)]
final class DisconnectMicrosoftConnectionRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkspaceAccessControl $access,
        private MicrosoftTenantAdministrationService $administration,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'confirmation' => 'required|string|in:DISCONNECT',
        ]);
        /** @var UserEntity $operator */
        $operator = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $operator,
            (string) $request->getAttribute('workspace_id'),
        );
        $connection = $this->administration->disconnect(
            $workspace,
            $operator,
            new Id((string) $request->getAttribute('connection_id')),
        );

        return new JsonResponse(
            ['state' => $connection->getState()->value],
            headers: ['Cache-Control' => 'no-store'],
        );
    }
}
