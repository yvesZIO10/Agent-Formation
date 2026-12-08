<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Learning\Application\Assignments;
use Learning\Application\OnboardingRules;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Resources\Api\TeamResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Exceptions\WorkspaceUserNotFoundException;

/** Adds a member of the workspace to a team, and removes one. */
#[Route(path: '/[uuid:id]/teams/[uuid:tid]/members', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/teams/[uuid:tid]/members/[uuid:uid]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/teams/[uuid:tid]/members/[uuid:uid]/lead', method: RequestMethod::PUT)]
class TeamMembersRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private Assignments $assignments,
        private OnboardingRules $onboardingRules,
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

        $team = $ws->getTeam(new Id($request->getAttribute('tid')))
            ?? throw new NotFoundException(param: 'tid');

        // Marked lead of the team, or no longer (lot 6, palier 7, PR 4): a member of it only.
        if (str_ends_with($request->getUri()->getPath(), '/lead')) {
            $lead = ((array) $request->getParsedBody())['lead'] ?? null;
            if (!is_bool($lead)) {
                throw new UnprocessableEntityException('Say whether they lead the team.', 'lead');
            }
            if (!$team->setLead(new Id($request->getAttribute('uid')), $lead)) {
                throw new NotFoundException(param: 'uid');
            }

            return new JsonResponse(new TeamResource($team));
        }

        if ($request->getMethod() === RequestMethod::DELETE->value) {
            $team->removeUser(new Id($request->getAttribute('uid')));

            return new JsonResponse(new TeamResource($team));
        }

        $this->validator->validateRequest($request, [
            'user_id' => 'required|uuid',
        ]);

        /** @var object{user_id:string} */
        $payload = $request->getParsedBody();

        try {
            $member = $ws->getMember(new Id($payload->user_id));
        } catch (WorkspaceUserNotFoundException $th) {
            throw new NotFoundException(param: 'user_id', previous: $th);
        }
        $team->addUser($member);
        // What the team was given reaches whoever joins it, with the same due date.
        $this->assignments->reach($member, $ws);
        // Lot 14, PR 14.3 (Brief C3): Apply team & workspace automatic onboarding rules idempotently.
        $this->onboardingRules->applyForUser($ws, $member, $team);

        return new JsonResponse(new TeamResource($team));
    }
}
