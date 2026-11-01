<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Import\SharePointImportService;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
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

#[Route(path: '/bindings/[uuid:binding_id]/items/[*:item_id]/imports', method: RequestMethod::POST)]
final class CreateSharePointImportRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private SharePointBindingRepositoryInterface $bindings,
        private WorkFolderAccessControl $access,
        private WorkspaceKnowledgeAccessControl $knowledge,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private SharePointImportService $imports,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'confirmation' => 'required|string|in:IMPORT',
            'idempotency_key' => 'required|string|min:16|max:128',
            'etag' => 'string|max:255',
        ]);
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $workspaceId = new Id((string) $request->getAttribute('workspace_id'));
        $this->knowledge->denyUnlessGranted(Permission::WORKSPACE_OWNER, $actor, (string) $workspaceId);
        $binding = $this->bindings->findForWorkspaceAndId(
            $workspaceId,
            new Id((string) $request->getAttribute('binding_id')),
        );
        if ($binding === null) {
            throw new NotFoundException();
        }
        $this->access->denyUnlessGranted(Permission::WORK_FOLDER_EDIT, $actor, $binding->getWorkFolder());
        $connection = $binding->getSite()->getConnection();
        $clientId = $connection->getDelegatedClientId();
        $identity = $this->identities->findForWorkspaceConnectionAndUser($workspaceId, $connection, $actor);
        if ($clientId === null || $identity === null) {
            throw new NotFoundException();
        }
        /** @var object{idempotency_key:string,etag?:string} $body */
        $body = $request->getParsedBody();
        $job = $this->imports->request(
            $actor,
            $binding,
            new GraphSecurityContext(
                $workspaceId,
                $connection->getId(),
                $connection->getTenantId(),
                $clientId,
                GraphAccessMode::DELEGATED,
                'import',
                $identity->getObjectId(),
            ),
            (string) $request->getAttribute('item_id'),
            $body->etag ?? null,
            $body->idempotency_key,
        );

        return new JsonResponse([
            'id' => (string) $job->getId(),
            'state' => $job->getState()->value,
        ], StatusCode::ACCEPTED, ['Cache-Control' => 'no-store']);
    }
}
