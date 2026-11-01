<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Administration\MicrosoftTenantAdministrationService;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/** A Microsoft group stops giving a role in the workspace (trou n°4, 27/10). */
#[Route(
    path: '/connections/[uuid:connection_id]/group-bindings/[uuid:group_id]',
    method: RequestMethod::DELETE,
)]
final class RemoveGroupBindingRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $access,
        private MicrosoftTenantAdministrationService $administration,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $operator */
        $operator = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $operator,
            (string) $request->getAttribute('workspace_id'),
        );
        $this->administration->removeGroupBinding(
            $workspace,
            $operator,
            new Id((string) $request->getAttribute('connection_id')),
            new MicrosoftObjectId((string) $request->getAttribute('group_id')),
        );

        return new EmptyResponse();
    }
}
