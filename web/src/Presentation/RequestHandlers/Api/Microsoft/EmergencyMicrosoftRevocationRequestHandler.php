<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Security\EmergencyAccessRevocationService;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Security\AuthenticationContext;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

#[Route(path: '/emergency-revocations', method: RequestMethod::POST)]
final class EmergencyMicrosoftRevocationRequestHandler extends MicrosoftWorkspaceApi implements
    RequestHandlerInterface
{
    private const RECENT_SESSION_SECONDS = 300;

    public function __construct(
        private Validator $validator,
        private WorkspaceAccessControl $access,
        private MicrosoftTenantConnectionRepositoryInterface $connections,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private EmergencyAccessRevocationService $revocations,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'scope' => 'required|string|in:identity,connection,workspace,platform',
            'target_id' => 'sometimes|uuid',
            'reason' => 'required|string|min:8|max:160',
        ]);
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $actor,
            (string) $request->getAttribute('workspace_id'),
        );
        $context = $request->getAttribute(AuthenticationContext::class);
        if (
            !$context instanceof AuthenticationContext
            || $context->method !== AuthenticationContext::COOKIE
            || $context->session === null
            || !$context->session->wasIssuedWithin(self::RECENT_SESSION_SECONDS)
        ) {
            throw new HttpException(
                'Recent cookie authentication is required.',
                StatusCode::FORBIDDEN,
                errorCode: 'reauthentication_required',
            );
        }

        /** @var object{scope:string,target_id?:string,reason:string} $payload */
        $payload = $request->getParsedBody();
        $targetId = isset($payload->target_id)
            ? new Id($payload->target_id)
            : null;
        if ($payload->scope === 'workspace') {
            $this->revocations->revokeWorkspaceForReason(
                $actor,
                $workspace,
                $payload->reason,
            );
        } elseif ($payload->scope === 'connection' && $targetId !== null) {
            $connection = $this->connections->findForWorkspaceAndId(
                $workspace->getId(),
                $targetId,
            );
            if ($connection === null) {
                throw new NotFoundException();
            }
            $this->revocations->revokeConnectionForReason(
                $actor,
                $connection,
                $payload->reason,
            );
        } elseif (
            in_array($payload->scope, ['identity', 'platform'], true)
            && $targetId !== null
        ) {
            if ($payload->scope === 'platform' && $actor->getRole() !== Role::ADMIN) {
                throw new HttpException(statusCode: StatusCode::FORBIDDEN);
            }
            $identity = $this->identities->findForWorkspaceAndId(
                $workspace->getId(),
                $targetId,
            );
            if ($identity === null) {
                throw new NotFoundException();
            }
            $this->revocations->revokeIdentityForReason(
                $actor,
                $identity,
                $payload->reason,
            );
        } else {
            throw new HttpException(
                'A target identifier is required for this scope.',
                StatusCode::UNPROCESSABLE_ENTITY,
            );
        }

        return new JsonResponse(
            ['status' => 'revoked'],
            headers: ['Cache-Control' => 'no-store'],
        );
    }
}
