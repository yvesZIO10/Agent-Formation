<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Rag;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rag\Application\Services\RagControlPlaneService;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

#[Route(path: '/documents/[uuid:document_id]', method: RequestMethod::DELETE)]
final class RemoveRagDocumentRequestHandler extends RagWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $workspaceAccess,
        private WorkFolderAccessControl $folderAccess,
        private RagControlPlaneService $controlPlane,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $workspace = $this->workspaceAccess->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $actor,
            (string) $request->getAttribute('workspace_id'),
        );
        $document = $this->controlPlane->findDocument(
            $workspace,
            new Id((string) $request->getAttribute('document_id')),
        );
        if ($document === null) {
            throw new NotFoundException();
        }
        $this->folderAccess->denyUnlessGranted(
            Permission::WORK_FOLDER_EDIT,
            $actor,
            $document->getBinding()->getWorkFolder(),
        );
        $this->controlPlane->removeDocument($document);
        $this->audit?->recordBestEffort(
            'rag.document_removal_requested',
            'accepted',
            'user',
            (string) $actor->getId(),
            'rag_remote_document',
            (string) $document->getId(),
            (string) $workspace->getId(),
        );

        return new JsonResponse(
            ['status' => $document->getStatus()->value],
            StatusCode::ACCEPTED,
            ['Cache-Control' => 'no-store'],
        );
    }
}
