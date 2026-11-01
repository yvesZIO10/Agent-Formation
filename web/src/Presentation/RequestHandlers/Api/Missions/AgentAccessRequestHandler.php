<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Missions;

use AgentWork\Application\AgentDefinitions;
use AgentWork\Domain\MissionException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Application\WorkspaceRoles;
use Workspace\Domain\Entities\WorkspaceEntity;

/** The workspace owner's positions, members' roles and who sees which Agent (trous n°3 et 5). */
#[Route('/missions/agent-access', RequestMethod::GET)]
#[Route('/missions/agent-access', RequestMethod::POST)]
#[Route('/missions/agent-access/role', RequestMethod::POST)]
final class AgentAccessRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private AgentDefinitions $agents, private WorkspaceRoles $roles)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $workspace = $request->getAttribute(WorkspaceEntity::class);
            $user = $request->getAttribute(UserEntity::class);
            if (!$workspace instanceof WorkspaceEntity || !$user instanceof UserEntity) {
                throw new MissionException('authentication_required', 401);
            }
            if (!$workspace->getOwner()->getId()->equals($user->getId())) {
                throw new MissionException('workspace_owner_required', 403);
            }
            $agents = array_map(static fn (array $agent): array => [
                'id' => (string) $agent['id'],
                'name' => (string) $agent['name'],
                'usage' => (string) ($agent['usage'] ?? ''),
            ], $this->agents->availableFor($workspace));
            $input = json_decode((string) json_encode($request->getParsedBody()), true) ?? [];
            $role = str_ends_with($request->getUri()->getPath(), '/role');
            if ($role) {
                $this->roles->set(
                    $workspace,
                    $user,
                    (string) ($input['user_id'] ?? ''),
                    (string) ($input['role'] ?? ''),
                );
            }
            $settings = $request->getMethod() === 'GET' || $role
                ? $this->agents->audience()->settings($workspace)
                : $this->agents->audience()->save($workspace, $user, $input, array_column($agents, 'id'));

            return new JsonResponse(
                $settings + [
                    'agent_list' => $agents, 'member_list' => $this->members($workspace),
                    'team_list' => $this->agents->audience()->teams($workspace),
                ],
                headers: ['Cache-Control' => 'private, no-store'],
            );
        } catch (MissionException $error) {
            $status = match ($error->httpStatus) {
                401 => StatusCode::UNAUTHORIZED,
                403 => StatusCode::FORBIDDEN,
                404 => StatusCode::NOT_FOUND,
                409 => StatusCode::CONFLICT,
                default => StatusCode::UNPROCESSABLE_ENTITY,
            };

            return new JsonResponse(['code' => $error->reason], $status);
        }
    }

    /** @return list<array{id:string,email:string,name:string,owner:bool,role:string,from_microsoft:bool}> */
    private function members(WorkspaceEntity $workspace): array
    {
        $owner = $workspace->getOwner();
        $members = [];
        foreach ([$owner, ...iterator_to_array($workspace->getUsers(), false)] as $member) {
            $members[(string) $member->getId()] ??= [
                'id' => (string) $member->getId(),
                'email' => (string) $member->getEmail()?->value,
                'name' => trim($member->getFirstName()->value . ' ' . $member->getLastName()->value),
                'owner' => $member->getId()->equals($owner->getId()),
            ] + $this->roles->roleOf($workspace, $member);
        }

        return array_values($members);
    }
}
