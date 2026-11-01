<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rag\Application\Services\ManagedRagReconciliationService;
use Rag\Application\Services\RagControlPlaneService;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\ValueObjects\RagProvider;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

/**
 * « Vérifier maintenant »: one read from Pinecone, which clears an
 * interrupted connection when the service answers. The scheduler runs the
 * same check every minute; this spares the admin the wait (or a CLI command).
 */
#[Route(path: '/[uuid:id]/knowledge/verify', method: RequestMethod::POST)]
final class VerifyWorkspaceKnowledgeRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceRepositoryInterface $workspaces,
        private RagWorkspaceConnectionRepositoryInterface $connections,
        private ManagedRagReconciliationService $reconciliation,
        private RagControlPlaneService $controlPlane,
        private ?SecurityAuditTrail $audit = null,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspaces->ofId(new Id((string) $request->getAttribute('id')));
        $connection = $this->connections->findForWorkspace($workspace->getId(), RagProvider::PINECONE);
        if ($connection !== null && $connection->isEnabled()) {
            $this->reconciliation->probeConnection($connection);
        }
        $status = $this->controlPlane->workspaceActivationStatus($workspace);

        /** @var UserEntity|null $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $this->audit?->recordBestEffort(
            'rag.connection_verified',
            $status['connection_healthy'] ? 'success' : 'failed',
            'user',
            $actor === null ? null : (string) $actor->getId(),
            'rag_workspace_connection',
            $connection === null ? null : (string) $connection->getId(),
            (string) $workspace->getId(),
            [],
        );

        return new JsonResponse($status, headers: ['Cache-Control' => 'no-store']);
    }
}
