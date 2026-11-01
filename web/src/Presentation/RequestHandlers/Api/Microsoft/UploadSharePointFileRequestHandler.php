<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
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

#[Route(path: '/bindings/[uuid:binding_id]/uploads', method: RequestMethod::POST)]
final class UploadSharePointFileRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(private Validator $validator, private SharePointBindingRepositoryInterface $bindings, private DataUnitRepositoryInterface $units, private WorkFolderAccessControl $access, private WorkspaceKnowledgeAccessControl $knowledge, private SharePointWriteApiSupport $support, private SharePointWriteService $writes)
    {
    }
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, ['source_unit_id' => 'required|uuid', 'parent_item_id' => 'required|string|max:255', 'name' => 'required|string|max:255', 'mime' => 'required|string|max:127', 'confirmation_token' => 'required|string|min:32|max:64', 'idempotency_key' => 'required|string|min:16|max:128']);
        /** @var UserEntity $actor */ $actor = $request->getAttribute(UserEntity::class);
        $workspaceId = new Id((string) $request->getAttribute('workspace_id'));
        $this->knowledge->denyUnlessGranted(Permission::WORKSPACE_OWNER, $actor, (string) $workspaceId);
        $binding = $this->bindings->findForWorkspaceAndId($workspaceId, new Id((string) $request->getAttribute('binding_id')));
        if ($binding === null) {
            throw new NotFoundException();
        }
        $this->access->denyUnlessGranted(Permission::WORK_FOLDER_EDIT, $actor, $binding->getWorkFolder());
        /** @var object{source_unit_id:string,parent_item_id:string,name:string,mime:string,confirmation_token:string,idempotency_key:string} $body */ $body = $request->getParsedBody();
        try {
            $source = $this->units->ofId(new Id($body->source_unit_id));
        } catch (DataUnitNotFoundException) {
            throw new NotFoundException();
        }
        if (!$source instanceof FileUnitEntity) {
            throw new NotFoundException();
        }
        $operation = $this->writes->upload($actor, $binding, $this->support->delegatedContext($workspaceId, $binding, $actor), $source, $body->confirmation_token, $body->parent_item_id, $body->name, $body->mime, $body->idempotency_key);
        return new JsonResponse(['id' => (string) $operation->getId(), 'state' => $operation->getState()->value, 'item_id' => $operation->getResultItemId(), 'etag' => $operation->getResultEtag(), 'web_url' => $operation->getResultWebUrl(), 'uploaded_bytes' => $operation->getUploadedBytes(), 'chunks' => $operation->getChunkCount(), 'error_code' => $operation->getErrorCode()], StatusCode::ACCEPTED, ['Cache-Control' => 'no-store']);
    }
}
