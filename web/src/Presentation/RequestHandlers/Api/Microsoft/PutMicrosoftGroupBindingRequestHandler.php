<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Administration\MicrosoftTenantAdministrationService;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

#[Route(
    path: '/connections/[uuid:connection_id]/group-bindings/[uuid:group_id]',
    method: RequestMethod::PUT,
)]
final class PutMicrosoftGroupBindingRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkspaceKnowledgeAccessControl $access,
        private MicrosoftTenantAdministrationService $administration,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'role' => 'required|string|in:viewer,editor,manager',
        ]);
        /** @var UserEntity $operator */
        $operator = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $operator,
            (string) $request->getAttribute('workspace_id'),
        );
        /** @var object{role:string} $payload */
        $payload = $request->getParsedBody();
        $binding = $this->administration->putGroupBinding(
            $workspace,
            $operator,
            new Id((string) $request->getAttribute('connection_id')),
            new MicrosoftObjectId((string) $request->getAttribute('group_id')),
            WorkspaceMembershipRole::from($payload->role),
        );

        return new JsonResponse([
            'id' => (string) $binding->getId(),
            'role' => $binding->getRole()->value,
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
