<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Import\SharePointImportService;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointDocumentProvenanceRepositoryInterface;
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

#[Route(path: '/provenance/[uuid:provenance_id]/freshness', method: RequestMethod::POST)]
final class RefreshSharePointProvenanceRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private SharePointDocumentProvenanceRepositoryInterface $provenance,
        private WorkFolderAccessControl $access,
        private WorkspaceKnowledgeAccessControl $knowledge,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private SharePointImportService $imports,
    ) {
    }
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $workspaceId = new Id((string) $request->getAttribute('workspace_id'));
        $this->knowledge->denyUnlessGranted(Permission::WORKSPACE_OWNER, $actor, (string) $workspaceId);
        $record = $this->provenance->findForWorkspaceAndId(
            $workspaceId,
            new Id((string) $request->getAttribute('provenance_id')),
        );
        if ($record === null) {
            throw new NotFoundException();
        }
        $this->access->denyUnlessGranted(Permission::WORK_FOLDER_READ, $actor, $record->getWorkFolder());
        $connection = $record->getSite()->getConnection();
        $clientId = $connection->getDelegatedClientId();
        $identity = $this->identities->findForWorkspaceConnectionAndUser($workspaceId, $connection, $actor);
        if ($clientId === null || $identity === null) {
            throw new NotFoundException();
        }
        $this->imports->freshness($record, new GraphSecurityContext(
            $workspaceId,
            $connection->getId(),
            $connection->getTenantId(),
            $clientId,
            GraphAccessMode::DELEGATED,
            'import',
            $identity->getObjectId(),
        ));
        return new JsonResponse(['state' => $record->getState()->value], headers: ['Cache-Control' => 'no-store']);
    }
}
