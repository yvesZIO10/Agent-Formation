<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\SharePointSources;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Domain\Repositories\SharePointSourceScopeRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Doctrine\ORM\EntityManagerInterface;

#[Route(path: '/[uuid:source_id]/sync', method: RequestMethod::POST)]
final class SyncSharePointSourceRequestHandler extends SharePointSourcesApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $access,
        private SharePointSourceScopeRepositoryInterface $sources,
        private EntityManagerInterface $em,
        private \Microsoft\Application\Import\SharePointImportService $imports,
    ) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */ $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(Permission::WORKSPACE_OWNER, $user, (string) $request->getAttribute('workspace_id'));
        if (!$workspace->getOwner()->getId()->equals($user->getId())) { throw new NotFoundException(); }
        $source = $this->sources->findForWorkspaceAndId($workspace->getId(), new Id((string) $request->getAttribute('source_id')));
        if ($source === null) { throw new NotFoundException(); }
        // The import worker owns enumeration and indexing. This transition is
        // idempotent and makes the requested work visible immediately.
        $source->resume();
        // « Réessayer » used to resync only: files that had failed kept the
        // same version, hence the same import, and were never tried again.
        $requeued = $this->imports->requeueFailedForBinding($source->getBinding());
        $this->em->flush();
        return new JsonResponse(['state' => $source->getState()->value, 'requeued' => $requeued], headers: ['Cache-Control' => 'no-store']);
    }
}
