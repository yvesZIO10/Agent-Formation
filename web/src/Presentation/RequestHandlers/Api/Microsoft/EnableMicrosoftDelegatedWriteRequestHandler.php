<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Microsoft\Domain\Repositories\MicrosoftSelectedGrantRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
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
use User\Domain\Entities\UserEntity;

#[Route(path: '/connections/[uuid:connection_id]/grants/[uuid:grant_id]/enable-write', method: RequestMethod::POST)]
final class EnableMicrosoftDelegatedWriteRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $access,
        private MicrosoftSelectedGrantRepositoryInterface $grants,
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
        $grant = $this->grants->findForWorkspaceAndId(
            $workspace->getId(),
            new Id((string) $request->getAttribute('grant_id')),
        );
        if (
            $grant === null
            || !$grant->getConnection()->getId()->equals(new Id((string) $request->getAttribute('connection_id')))
            || $grant->getMode() !== GraphAccessMode::DELEGATED
            || $grant->getRequiredRole() !== SelectedGrantRole::READ
        ) {
            throw new NotFoundException();
        }

        $payload = (array) ($request->getParsedBody() ?? []);
        if (($payload['confirmation'] ?? null) !== 'ENABLE_DELEGATED_WRITE') {
            return new JsonResponse(['code' => 'WRITE_ENABLE_CONFIRMATION_REQUIRED'], StatusCode::UNPROCESSABLE_ENTITY);
        }

        $grant->requireDelegatedWrite();
        $this->entityManager->flush();
        $this->audit?->recordBestEffort(
            'microsoft.graph.delegated_write_enabled',
            'success',
            'user',
            (string) $operator->getId(),
            'microsoft_grant',
            (string) $grant->getId(),
            (string) $workspace->getId(),
            [],
        );

        return new JsonResponse([
            'id' => (string) $grant->getId(),
            'state' => $grant->getState()->value,
            'role' => $grant->getRequiredRole()->value,
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
