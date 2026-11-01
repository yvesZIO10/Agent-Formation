<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointConnectionService;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[Route(path: '/bindings/[uuid:binding_id]/revalidate', method: RequestMethod::POST)]
final class RevalidateSharePointBindingRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private SharePointBindingRepositoryInterface $bindings,
        private WorkFolderAccessControl $access,
        private WorkspaceKnowledgeAccessControl $knowledge,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private SharePointConnectionService $service,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $operator */
        $operator = $request->getAttribute(UserEntity::class);
        $workspaceId = new Id((string) $request->getAttribute('workspace_id'));
        $this->knowledge->denyUnlessGranted(Permission::WORKSPACE_OWNER, $operator, (string) $workspaceId);
        $binding = $this->bindings->findForWorkspaceAndId(
            $workspaceId,
            new Id((string) $request->getAttribute('binding_id')),
        );
        if ($binding === null) {
            throw new NotFoundException();
        }
        $this->access->denyUnlessGranted(Permission::WORK_FOLDER_EDIT, $operator, $binding->getWorkFolder());
        $connection = $binding->getSite()->getConnection();
        $clientId = $connection->getDelegatedClientId();
        $identity = $this->identities->findForWorkspaceConnectionAndUser(
            $workspaceId,
            $connection,
            $operator,
        );
        if ($clientId === null || $identity === null) {
            throw new NotFoundException();
        }
        $context = new GraphSecurityContext(
            $workspaceId,
            $connection->getId(),
            $connection->getTenantId(),
            $clientId,
            GraphAccessMode::DELEGATED,
            'binding_revalidate',
            $identity->getObjectId(),
        );
        $this->service->revalidateBinding($operator, $binding, $context);

        return new JsonResponse(['state' => $binding->getState()->value], headers: [
            'Cache-Control' => 'no-store',
        ]);
    }
}
