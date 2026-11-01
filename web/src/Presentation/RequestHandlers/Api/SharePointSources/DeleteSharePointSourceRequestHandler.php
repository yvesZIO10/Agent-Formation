<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\SharePointSources;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Domain\Repositories\SharePointSourceScopeRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointDocumentProvenanceRepositoryInterface;
use Rag\Application\Services\ManagedRagIngestionService;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:source_id]', method: RequestMethod::DELETE)]
final class DeleteSharePointSourceRequestHandler extends SharePointSourcesApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $access,
        private SharePointSourceScopeRepositoryInterface $sources,
        private SharePointDocumentProvenanceRepositoryInterface $provenance,
        private ManagedRagIngestionService $managedRag,
        private EntityManagerInterface $em,
    ) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */ $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(Permission::WORKSPACE_OWNER, $user, (string) $request->getAttribute('workspace_id'));
        if (!$workspace->getOwner()->getId()->equals($user->getId())) { throw new NotFoundException(); }
        $source = $this->sources->findForWorkspaceAndId($workspace->getId(), new Id((string) $request->getAttribute('source_id')));
        if ($source === null) { throw new NotFoundException(); }
        $records = $this->provenance->listForBinding($workspace->getId(), $source->getBinding()->getId());
        // Make disconnection authoritative locally before any remote request.
        // In-flight imports recheck this binding before ingestion.
        $source->getBinding()->revoke();
        foreach ($records as $record) {
            $record->markSourceMissing();
        }
        $this->sources->remove($source);
        $this->em->flush();
        // Durable delete intents, sent by the reconciliation worker: no provider
        // call per document inside this request, and no file left behind when
        // one of them fails.
        foreach ($records as $record) {
            $this->managedRag->remove($record, deferred: true);
        }
        return new JsonResponse(['removed' => true], headers: ['Cache-Control' => 'no-store']);
    }
}
