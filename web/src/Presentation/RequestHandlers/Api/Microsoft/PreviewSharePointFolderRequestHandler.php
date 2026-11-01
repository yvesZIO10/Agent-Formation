<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Write\SharePointWriteService;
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

#[Route(path: '/bindings/[uuid:binding_id]/folders/preview', method: RequestMethod::POST)]
final class PreviewSharePointFolderRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(private Validator $validator, private SharePointBindingRepositoryInterface $bindings, private WorkFolderAccessControl $access, private WorkspaceKnowledgeAccessControl $knowledge, private SharePointWriteApiSupport $support, private SharePointWriteService $writes)
    {
    }
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, ['parent_item_id' => 'required|string|max:255', 'name' => 'required|string|max:255']);
        /** @var UserEntity $actor */ $actor = $request->getAttribute(UserEntity::class);
        $workspaceId = new Id((string) $request->getAttribute('workspace_id'));
        $this->knowledge->denyUnlessGranted(Permission::WORKSPACE_OWNER, $actor, (string) $workspaceId);
        $binding = $this->bindings->findForWorkspaceAndId($workspaceId, new Id((string) $request->getAttribute('binding_id')));
        if ($binding === null) {
            throw new NotFoundException();
        }
        $this->access->denyUnlessGranted(Permission::WORK_FOLDER_EDIT, $actor, $binding->getWorkFolder());
        /** @var object{parent_item_id:string,name:string} $body */ $body = $request->getParsedBody();
        $preview = $this->writes->previewFolder($actor, $binding, $this->support->delegatedContext($workspaceId, $binding, $actor), $body->parent_item_id, $body->name);
        return new JsonResponse(['confirmation_token' => $preview->confirmationToken, 'expires_at' => $preview->expiresAt->format(DATE_ATOM), 'action' => $preview->action, 'destination' => $preview->destination, 'name' => $preview->name, 'size' => $preview->size], headers: ['Cache-Control' => 'no-store']);
    }
}
