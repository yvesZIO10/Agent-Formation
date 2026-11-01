<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Domain\Repositories\EnterpriseOnboardingRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[Route(path: '/onboarding/[uuid:draft_id]', method: RequestMethod::GET)]
final class ReadEnterpriseOnboardingStatusRequestHandler extends MicrosoftWorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $access,
        private EnterpriseOnboardingRepositoryInterface $drafts,
        private EntityManagerInterface $entityManager,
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
        $draft = $this->drafts->findForWorkspaceAndId(
            $workspace->getId(),
            new Id((string) $request->getAttribute('draft_id')),
        );
        if ($draft === null) {
            throw new NotFoundException();
        }

        $draft->expire(new DateTimeImmutable());
        $this->entityManager->flush();

        return new JsonResponse([
            'id' => (string) $draft->getId(),
            'state' => $draft->getState()->value,
            'channel' => $draft->getChannel()->value,
            'tenant_ref' => substr(hash('sha256', $draft->getExpectedTenantId()->value), 0, 12),
            'expires_at' => $draft->getExpiresAt()->format(DATE_ATOM),
            'updated_at' => $draft->getUpdatedAt()->format(DATE_ATOM),
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
