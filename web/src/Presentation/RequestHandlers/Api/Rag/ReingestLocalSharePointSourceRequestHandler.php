<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Rag;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rag\Application\Services\RagControlPlaneService;
use Rag\Domain\ValueObjects\RagDocumentStatus;
use Rag\Infrastructure\Pinecone\PineconeClientException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

#[Route(path: '/sharepoint-provenances/[uuid:provenance_id]/ingest', method: RequestMethod::POST)]
final class ReingestLocalSharePointSourceRequestHandler extends RagWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $workspaceAccess,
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
        $record = $this->controlPlane->findLocalSharePointSource(
            $workspace,
            new Id((string) $request->getAttribute('provenance_id')),
        );
        if ($record === null) {
            throw new NotFoundException();
        }
        $this->folderAccess->denyUnlessGranted(Permission::WORK_FOLDER_EDIT, $actor, $record->getWorkFolder());
        if (!$this->controlPlane->canIngestForWorkspace($workspace)) {
            throw new PineconeClientException('PINECONE_ENVIRONMENT_DISABLED');
        }
        $document = $this->controlPlane->reingestLocalSharePointSource($record);
        if ($document === null) {
            throw new PineconeClientException('PINECONE_ENVIRONMENT_DISABLED');
        }
        if ($document->getStatus() === RagDocumentStatus::FAILED) {
            throw new PineconeClientException($document->getErrorCode() ?: 'PINECONE_REQUEST_FAILED');
        }
        $this->audit?->recordBestEffort(
            'rag.local_sharepoint_source_ingestion_requested',
            'accepted',
            'user',
            (string) $actor->getId(),
            'sharepoint_document_provenance',
            (string) $record->getId(),
            (string) $workspace->getId(),
        );

        return new JsonResponse([
            'status' => 'accepted',
            'document_status' => $document->getStatus()->value,
            'message' => __('Indexing started for the existing local copy.'),
        ], StatusCode::ACCEPTED, ['Cache-Control' => 'no-store']);
    }
}
