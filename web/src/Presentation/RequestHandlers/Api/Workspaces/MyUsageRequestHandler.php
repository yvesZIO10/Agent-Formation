<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Application\Services\Credits;
use DateTimeImmutable;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Transparent personal usage overview for every member of a workspace (Claude-like Usage screen).
 *
 * Accessible to any active workspace member (Owner, Admin, Creator, Learner) while strictly respecting
 * role-based privacy: returns ONLY the caller's own spend/cap/recent activity and high-level company pool
 * status — never other members' spend, emails, plan pricing, or billing invoices.
 */
#[Route(path: '/[uuid:id]/usage/me', method: RequestMethod::GET)]
class MyUsageRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Credits $credits,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(
            Permission::WORKSPACE_READ,
            $user,
            $request->getAttribute('id'),
        );

        $effectiveRole = $this->ac->roleOf($user, $workspace) ?? WorkspaceMembershipRole::LEARNER;
        $isOwner = $effectiveRole === WorkspaceMembershipRole::OWNER;
        $entitled = $workspace->getEntitledSubscription();
        $now = new DateTimeImmutable();

        $usage = $workspace->isPersonal()
            ? [
                'cycle' => [
                    'started_at' => $now->modify('-30 days')->getTimestamp(),
                    'renews_at' => null,
                    'days_elapsed' => 0,
                    'days_total' => 30,
                    'pace_pct' => null,
                ],
                'me' => [
                    'spent_cycle' => 0.0,
                    'spent_today' => 0.0,
                    'cap' => null,
                    'cap_source' => null,
                    'cap_left' => null,
                    'cap_pct' => null,
                    'kinds' => [],
                    'recent' => [],
                ],
                'company' => [
                    'plan' => 0.0,
                    'plan_used' => 0.0,
                    'plan_left' => 0.0,
                    'plan_pct' => 0.0,
                    'my_share_pct' => 0.0,
                    'added' => 0.0,
                    'allocated' => 0.0,
                    'available' => 0.0,
                    'negative' => 0.0,
                ],
            ]
            : $this->credits->memberUsage($workspace, $user);

        return new JsonResponse(
            [
                'data' => [
                    'workspace' => [
                        'id' => $workspace->getId()->getValue()->toString(),
                        'name' => $workspace->getName()->value,
                        'is_personal' => $workspace->isPersonal(),
                        'plan_title' => $entitled?->getPlan()->getTitle()->value,
                        'has_subscription' => $entitled !== null,
                    ],
                    'role' => $effectiveRole->value,
                    'is_owner' => $isOwner,
                    'cycle' => $usage['cycle'],
                    'me' => $usage['me'],
                    'company' => $usage['company'],
                    'assistant_daily' => null,
                    'updated_at' => $now->getTimestamp(),
                ],
            ],
            headers: ['Cache-Control' => 'no-store, private'],
        );
    }
}
