<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Learning\Application\Assignments;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\WorkspaceResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Application\Commands\AcceptInvitationCommand;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Exceptions\InvitationEmailMismatchException;
use Workspace\Domain\Exceptions\InvitationNotFoundException;
use Workspace\Domain\Exceptions\MemberCapExceededException;
use Workspace\Domain\Exceptions\SeatsExhaustedException;

#[Route(path: '/invitations/accept', method: RequestMethod::POST)]
class AcceptInvitationRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private Assignments $assignments,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'token' => 'required|string|max:128',
        ]);

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        /** @var object{token:string} */
        $payload = $request->getParsedBody();

        try {
            /** @var WorkspaceEntity */
            $ws = $this->dispatcher->dispatch(
                new AcceptInvitationCommand($user, $payload->token)
            );
        } catch (InvitationNotFoundException $th) {
            // Unknown, expired and already used read the same.
            throw new NotFoundException(param: 'token', previous: $th);
        } catch (InvitationEmailMismatchException $th) {
            throw new HttpException(
                message: $th->getMessage(),
                statusCode: StatusCode::FORBIDDEN,
                previous: $th,
                errorCode: $th->unverified
                    ? 'invitation_email_unverified'
                    : 'invitation_email_mismatch',
            );
        } catch (MemberCapExceededException $th) {
            throw new HttpException(
                message: $th->getMessage(),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                previous: $th,
                errorCode: $th instanceof SeatsExhaustedException ? 'seats_exhausted' : 'member_cap_reached',
            );
        }

        // What the whole company was given reaches whoever joins it.
        $this->assignments->reach($user, $ws);

        return new JsonResponse(new WorkspaceResource($ws));
    }
}
