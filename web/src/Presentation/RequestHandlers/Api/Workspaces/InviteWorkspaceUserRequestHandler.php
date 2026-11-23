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
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Email\EmailDeliveryException;
use User\Domain\Entities\UserEntity;
use Workspace\Application\Commands\InviteMemberCommand;
use Workspace\Domain\Entities\WorkspaceInvitationEntity;
use Workspace\Domain\Exceptions\MemberAlreadyJoinedException;
use Workspace\Domain\Exceptions\MemberCapExceededException;
use Workspace\Domain\Exceptions\SeatsExhaustedException;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

#[Route(path: '/[uuid:id]/invitations', method: RequestMethod::POST)]
class InviteWorkspaceUserRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private Dispatcher $dispatcher
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var object{email:string,role?:string} */
        $payload = $request->getParsedBody();
        $role = $this->validateRequest($request);

        try {
            $cmd = new InviteMemberCommand(
                $request->getAttribute("id"),
                $payload->email,
                $role
            );
            // The e-mail says who invites.
            $by = $request->getAttribute(\User\Domain\Entities\UserEntity::class);
            if ($by instanceof \User\Domain\Entities\UserEntity) {
                $cmd->invitedBy = trim($by->getFirstName()->value . ' ' . $by->getLastName()->value) ?: null;
            }

            /** @var WorkspaceInvitationEntity */
            $invitation = $this->dispatcher->dispatch($cmd);
        } catch (WorkspaceNotFoundException $th) {
            throw new NotFoundException(previous: $th);
        } catch (MemberAlreadyJoinedException $th) {
            throw new HttpException(
                message: 'This person is already a member.',
                statusCode: StatusCode::CONFLICT,
                param: 'email',
                previous: $th,
                errorCode: 'member_already_joined',
            );
        } catch (MemberCapExceededException $th) {
            throw new HttpException(
                message: $th->getMessage(),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                previous: $th,
                errorCode: $th instanceof SeatsExhaustedException ? 'seats_exhausted' : 'member_cap_reached',
            );
        } catch (EmailDeliveryException $th) {
            throw new HttpException(
                message: 'The invitation e-mail could not be sent. Nothing was saved: try again.',
                statusCode: StatusCode::BAD_GATEWAY,
                previous: $th,
                errorCode: 'invitation_email_failed',
            );
        }

        return new JsonResponse(
            new WorkspaceResource(
                $invitation->getWorkspace(),
                ['private', 'user', 'invitations']
            )
        );
    }

    private function validateRequest(ServerRequestInterface $req): WorkspaceMembershipRole
    {
        /** @var UserEntity */
        $user = $req->getAttribute(UserEntity::class);

        $ws = $this->ac->getGrantedWorkspace(
            Permission::WORKSPACE_MANAGE,
            $user,
            $req->getAttribute("id")
        );

        $this->validator->validateRequest($req, [
            'email' => 'required|email',
            'role' => 'sometimes|string|in:admin,creator,learner',
        ]);

        $role = WorkspaceMembershipRole::from(
            $req->getParsedBody()->role ?? WorkspaceMembershipRole::LEARNER->value
        );

        if (!$this->ac->roleOf($user, $ws)->outranks($role)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        return $role;
    }
}
