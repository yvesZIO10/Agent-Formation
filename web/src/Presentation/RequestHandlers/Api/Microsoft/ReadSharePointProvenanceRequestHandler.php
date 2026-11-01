<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Domain\Repositories\SharePointDocumentProvenanceRepositoryInterface;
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

#[Route(path: '/provenance/[uuid:provenance_id]', method: RequestMethod::GET)]
final class ReadSharePointProvenanceRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private SharePointDocumentProvenanceRepositoryInterface $provenance,
        private WorkFolderAccessControl $access,
        private WorkspaceKnowledgeAccessControl $knowledge,
    ) {
    }
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $this->knowledge->denyUnlessGranted(Permission::WORKSPACE_READ, $actor, (string) $request->getAttribute('workspace_id'));
        $record = $this->provenance->findForWorkspaceAndId(
            new Id((string) $request->getAttribute('workspace_id')),
            new Id((string) $request->getAttribute('provenance_id')),
        );
        if ($record === null) {
            throw new NotFoundException();
        }
        $this->access->denyUnlessGranted(Permission::WORK_FOLDER_READ, $actor, $record->getWorkFolder());
        return new JsonResponse([
            'id' => (string) $record->getId(),
            'state' => $record->getState()->value,
            'source_version' => $record->getSourceVersion(),
            'etag' => $record->getEtag(),
            'sha256' => $record->getContentHash(),
            'size' => $record->getSize(),
            'mime_type' => $record->getMimeType(),
            'modified_at' => $record->getSourceModifiedAt()?->format(DATE_ATOM),
            'pipeline_version' => $record->getPipelineVersion(),
            'untrusted_external_content' => $record->isSourceUntrusted(),
            'open_url' => '/api/workspaces/' . rawurlencode((string) $record->getWorkspace()->getId())
                . '/microsoft/bindings/' . rawurlencode((string) $record->getBinding()->getId())
                . '/items/' . rawurlencode($record->getItemId()) . '/open',
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
