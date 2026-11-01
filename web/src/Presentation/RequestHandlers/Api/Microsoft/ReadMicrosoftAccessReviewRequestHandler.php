<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Governance\MicrosoftAccessReviewService;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[Route(path: '/connections/[uuid:connection_id]/access-review', method: RequestMethod::GET)]
final class ReadMicrosoftAccessReviewRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(private WorkspaceKnowledgeAccessControl $access, private MicrosoftTenantConnectionRepositoryInterface $connections, private MicrosoftAccessReviewService $reviews)
    {
    }
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $actor */ $actor = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(Permission::WORKSPACE_OWNER, $actor, (string) $request->getAttribute('workspace_id'));
        $connection = $this->connections->findForWorkspaceAndId($workspace->getId(), new Id((string) $request->getAttribute('connection_id')));
        if ($connection === null) {
            throw new NotFoundException();
        }
        return new JsonResponse($this->reviews->report($connection), headers: ['Cache-Control' => 'no-store']);
    }
}
