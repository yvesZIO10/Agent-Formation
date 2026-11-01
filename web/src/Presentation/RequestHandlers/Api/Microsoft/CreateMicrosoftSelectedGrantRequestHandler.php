<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Microsoft\Domain\Entities\MicrosoftSelectedGrantEntity;
use Microsoft\Domain\Repositories\MicrosoftSelectedGrantRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

#[Route(path: '/connections/[uuid:connection_id]/grants', method: RequestMethod::POST)]
final class CreateMicrosoftSelectedGrantRequestHandler extends MicrosoftWorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkspaceKnowledgeAccessControl $access,
        private MicrosoftTenantConnectionRepositoryInterface $connections,
        private MicrosoftSelectedGrantRepositoryInterface $grants,
        private EntityManagerInterface $entityManager,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'site_id' => 'required|string|max:255',
            'mode' => 'required|string|in:delegated,service',
            'role' => 'required|string|in:read,write',
            'confirmation' => 'sometimes|nullable|string|max:64',
        ]);
        /** @var UserEntity $operator */
        $operator = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $operator,
            (string) $request->getAttribute('workspace_id'),
        );
        $connection = $this->connections->findForWorkspaceAndId(
            $workspace->getId(),
            new Id((string) $request->getAttribute('connection_id')),
        );
        if ($connection === null || !$connection->isActive()) {
            throw new NotFoundException();
        }
        /** @var object{site_id:string,mode:string,role:string} $payload */
        $payload = $request->getParsedBody();
        $mode = GraphAccessMode::from($payload->mode);
        $role = SelectedGrantRole::from($payload->role);
        $clientId = $mode === GraphAccessMode::DELEGATED
            ? $connection->getDelegatedClientId()
            : $connection->getServiceClientId();
        if ($clientId === null) {
            throw new NotFoundException();
        }
        $existing = $this->grants->findForWorkspaceConnectionSiteAndMode(
            $workspace->getId(),
            $connection,
            $payload->site_id,
            $mode,
        );
        if ($existing !== null) {
            if ($existing->getRequiredRole() !== $role) {
                if (
                    $mode === GraphAccessMode::DELEGATED
                    && $existing->getRequiredRole() === SelectedGrantRole::READ
                    && $role === SelectedGrantRole::WRITE
                    && ($payload->confirmation ?? null) === 'ENABLE_DELEGATED_WRITE'
                ) {
                    $existing->requireDelegatedWrite();
                    $this->entityManager->flush();
                    $this->audit?->recordBestEffort(
                        'microsoft.graph.delegated_write_enabled',
                        'success',
                        'user',
                        (string) $operator->getId(),
                        'microsoft_grant',
                        (string) $existing->getId(),
                        (string) $workspace->getId(),
                        ['mode' => $mode->value],
                    );
                    return new JsonResponse([
                        'id' => (string) $existing->getId(),
                        'state' => $existing->getState()->value,
                        'mode' => $existing->getMode()->value,
                        'role' => $existing->getRequiredRole()->value,
                        'site_ref' => substr(hash('sha256', $existing->getSiteId()), 0, 12),
                    ], headers: ['Cache-Control' => 'no-store']);
                }
                throw new DomainException('The registered Selected grant role does not match.');
            }
            return new JsonResponse([
                'id' => (string) $existing->getId(),
                'state' => $existing->getState()->value,
                'mode' => $existing->getMode()->value,
                'role' => $existing->getRequiredRole()->value,
                'site_ref' => substr(hash('sha256', $existing->getSiteId()), 0, 12),
            ], headers: ['Cache-Control' => 'no-store']);
        }
        $grant = new MicrosoftSelectedGrantEntity(
            $workspace,
            $connection,
            $clientId,
            $payload->site_id,
            $mode,
            $role,
        );
        $this->grants->add($grant);
        $this->entityManager->flush();
        $this->audit?->recordBestEffort(
            'microsoft.graph.selected_grant_registered',
            'success',
            'user',
            (string) $operator->getId(),
            'microsoft_grant',
            (string) $grant->getId(),
            (string) $workspace->getId(),
            ['mode' => $mode->value, 'role' => $grant->getRequiredRole()->value],
        );

        return new JsonResponse([
            'id' => (string) $grant->getId(),
            'state' => $grant->getState()->value,
            'mode' => $grant->getMode()->value,
            'role' => $grant->getRequiredRole()->value,
            'site_ref' => substr(hash('sha256', $grant->getSiteId()), 0, 12),
        ], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
    }
}
