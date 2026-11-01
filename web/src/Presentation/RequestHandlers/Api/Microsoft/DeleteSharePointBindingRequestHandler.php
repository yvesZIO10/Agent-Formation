<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\SharePoint\SharePointConnectionService;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[Route(path: '/bindings/[uuid:binding_id]', method: RequestMethod::DELETE)]
final class DeleteSharePointBindingRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private SharePointBindingRepositoryInterface $bindings,
        private WorkFolderAccessControl $access,
        private WorkspaceKnowledgeAccessControl $knowledge,
        private SharePointConnectionService $service,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'confirmation' => 'required|string|in:UNBIND',
        ]);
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
        $this->service->unbind($operator, $binding);

        return new JsonResponse(['state' => $binding->getState()->value], headers: [
            'Cache-Control' => 'no-store',
        ]);
    }
}
