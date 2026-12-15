<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\WorkspaceResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Exceptions\SeatsExhaustedException;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/** Changes the role of a member. */
#[Route(path: '/[uuid:id]/users/[uuid:uid]', method: RequestMethod::PATCH)]
class UpdateWorkspaceUserRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $ws = $this->ac->getGrantedWorkspace(
            Permission::WORKSPACE_MANAGE,
            $user,
            $request->getAttribute('id')
        );

        $this->validator->validateRequest($request, [
            'role' => 'required|string|in:admin,creator,learner',
        ]);

        /** @var object{role:string} */
        $payload = $request->getParsedBody();
        $role = WorkspaceMembershipRole::from($payload->role);

        $memberId = new Id($request->getAttribute('uid'));
        $current = $ws->roleOf($memberId) ?? throw new NotFoundException(param: 'uid');
        $actorRole = $this->ac->roleOf($user, $ws);

        if ($actorRole === null || !$actorRole->outranks($current) || !$actorRole->outranks($role)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        try {
            $ws->changeRole($memberId, $role);
        } catch (SeatsExhaustedException $th) {
            throw new HttpException(
                message: $th->creator
                    ? 'Every Creator seat is taken: the owner adds seats on the Subscription page.'
                    : 'Every Learner seat is taken: the owner adds seats on the Subscription page.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                previous: $th,
                errorCode: 'seats_exhausted',
            );
        }

        $this->audit?->recordBestEffort(
            'workspace.membership_role',
            'success',
            'user',
            (string) $user->getId()->getValue(),
            'membership',
            (string) $memberId,
            (string) $ws->getId()->getValue(),
            ['role' => $role->value],
        );

        return new JsonResponse(new WorkspaceResource($ws, ['private', 'user', 'invitations']));
    }
}
