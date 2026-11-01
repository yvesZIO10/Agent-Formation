<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Graph\SelectedPermissionProbe;
use Microsoft\Domain\Repositories\MicrosoftSelectedGrantRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use User\Domain\Entities\UserEntity;

#[Route(path: '/connections/[uuid:connection_id]/grants/[uuid:grant_id]/test', method: RequestMethod::POST)]
final class TestMicrosoftSelectedPermissionRequestHandler extends MicrosoftWorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $access,
        private MicrosoftSelectedGrantRepositoryInterface $grants,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private SelectedPermissionProbe $probe,
        private PersistentRateLimiter $rateLimiter,
        private EntityManagerInterface $entityManager,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $operator */
        $operator = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $operator,
            (string) $request->getAttribute('workspace_id'),
        );
        $decision = $this->rateLimiter->consume(
            'microsoft-permission-probe',
            (string) $workspace->getId() . ':' . (string) $operator->getId(),
            10,
            60,
        );
        if (!$decision->allowed) {
            return new JsonResponse(
                ['code' => 'RATE_LIMITED'],
                StatusCode::TOO_MANY_REQUESTS,
                ['Retry-After' => (string) $decision->retryAfter],
            );
        }
        $grant = $this->grants->findForWorkspaceAndId(
            $workspace->getId(),
            new Id((string) $request->getAttribute('grant_id')),
        );
        if (
            $grant === null
            || !$grant->getConnection()->getId()->equals(
                new Id((string) $request->getAttribute('connection_id')),
            )
        ) {
            throw new NotFoundException();
        }
        $payload = (array) ($request->getParsedBody() ?? []);
        if (
            $grant->getRequiredRole() === SelectedGrantRole::WRITE
            && ($payload['confirmation'] ?? null) !== 'VERIFY_WRITE'
        ) {
            return new JsonResponse([
                'code' => 'WRITE_PROBE_CONFIRMATION_REQUIRED',
                'message' => 'Confirm the controlled write probe before testing this grant.',
            ], StatusCode::UNPROCESSABLE_ENTITY);
        }
        $identityObjectId = null;
        if ($grant->getMode()->value === 'delegated') {
            $identity = $this->identities->findForWorkspaceConnectionAndUser(
                $workspace->getId(),
                $grant->getConnection(),
                $operator,
            );
            if ($identity === null || !$identity->isActive()) {
                return new JsonResponse([
                    'code' => 'DELEGATED_IDENTITY_REQUIRED',
                    'message' => 'Connect the current Avatawork account to the Microsoft tenant before verifying delegated access.',
                ], StatusCode::CONFLICT, ['Cache-Control' => 'no-store']);
            }
            $identityObjectId = $identity->getObjectId();
        }
        $result = $this->probe->probe(new GraphSecurityContext(
            $workspace->getId(),
            $grant->getConnection()->getId(),
            $grant->getConnection()->getTenantId(),
            $grant->getClientId(),
            $grant->getMode(),
            'permission_probe',
            $identityObjectId,
        ), $grant);
        $this->entityManager->flush();
        $this->audit?->recordBestEffort(
            'microsoft.graph.permission_probe',
            $result->status,
            'user',
            (string) $operator->getId(),
            'microsoft_grant',
            (string) $grant->getId(),
            (string) $workspace->getId(),
            ['reason' => $result->reason],
        );

        return new JsonResponse([
            'status' => $result->status,
            'reason' => $result->reason,
            'correlation_id' => $result->correlationId,
            'grant_state' => $grant->getState()->value,
            'observed_role' => $grant->getObservedRole()?->value,
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
