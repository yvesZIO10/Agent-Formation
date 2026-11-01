<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Governance\MicrosoftTenantRetirementService;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[Route(path: '/connections/[uuid:connection_id]/retire', method: RequestMethod::POST)]
final class RetireMicrosoftTenantRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(private Validator $validator, private WorkspaceAccessControl $access, private MicrosoftTenantConnectionRepositoryInterface $connections, private MicrosoftTenantRetirementService $retirement)
    {
    }
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, ['confirmation' => 'required|string|in:RETIRE_MICROSOFT_TENANT']);
        /** @var UserEntity $actor */ $actor = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(Permission::WORKSPACE_OWNER, $actor, (string) $request->getAttribute('workspace_id'));
        $connection = $this->connections->findForWorkspaceAndId($workspace->getId(), new Id((string) $request->getAttribute('connection_id')));
        if ($connection === null) {
            throw new NotFoundException();
        }
        return new JsonResponse(['state' => 'revoked', 'result' => $this->retirement->retire($actor, $connection)], headers: ['Cache-Control' => 'no-store']);
    }
}
