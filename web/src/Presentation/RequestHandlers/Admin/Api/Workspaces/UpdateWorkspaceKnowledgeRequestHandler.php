<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Repositories\SharePointSourceScopeRepositoryInterface;
use Microsoft\Domain\ValueObjects\SharePointSourceState;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rag\Application\Services\RagControlPlaneService;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

#[Route(path: '/[uuid:id]/knowledge', method: RequestMethod::PATCH)]
final class UpdateWorkspaceKnowledgeRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkspaceRepositoryInterface $workspaces,
        private RagControlPlaneService $controlPlane,
        private SharePointSourceScopeRepositoryInterface $sources,
        private EntityManagerInterface $entityManager,
        private ?SecurityAuditTrail $audit = null,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'effective_access_approved' => 'required|boolean',
        ]);
        /** @var object{effective_access_approved:bool} $payload */
        $payload = $request->getParsedBody();
        $workspace = $this->workspaces->ofId(new Id((string) $request->getAttribute('id')));
        $connection = $this->controlPlane->approveEffectiveAccess(
            $workspace,
            $payload->effective_access_approved,
        );
        if ($payload->effective_access_approved) {
            // A source blocked only because the pilot safeguard was not yet
            // approved must resume automatically. Other failures keep their
            // explicit user-facing action and are never retried blindly.
            foreach ($this->sources->listForWorkspace($workspace->getId()) as $source) {
                if (
                    $source->getState() === SharePointSourceState::ACTION_REQUIRED
                    && $source->getErrorCode() === 'KNOWLEDGE_SERVICE_CONFIGURATION_REQUIRED'
                ) {
                    $source->markPreparing($source->getSyncCursor());
                }
            }
            $this->entityManager->flush();
        }
        /** @var UserEntity|null $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $this->audit?->recordBestEffort(
            'rag.effective_access_approval_changed',
            'success',
            'user',
            $actor === null ? null : (string) $actor->getId(),
            'rag_workspace_connection',
            (string) $connection->getId(),
            (string) $workspace->getId(),
            ['approved' => $payload->effective_access_approved],
        );

        return new JsonResponse($this->controlPlane->workspaceActivationStatus($workspace), headers: [
            'Cache-Control' => 'no-store',
        ]);
    }
}
