<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Agent\Application\Captions;
use Agent\Application\CompanyLogos;
use Application;
use Exception;
use JsonSerializable;
use Presentation\Resources\DateTimeResource;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Workspace\Domain\Entities\WorkspaceEntity;

class WorkspaceResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private WorkspaceEntity $ws,
        private array $extend = []
    ) {
    }

    public function jsonSerialize(): array
    {
        $ws = $this->ws;

        $data = [
            'id' => $ws->getId(),
            'name' => $ws->getName(),
            'kind' => $ws->getKind()->value,
            'is_personal' => $ws->isPersonal(),
            'created_at' => new DateTimeResource($ws->getCreatedAt()),
            'updated_at' => new DateTimeResource($ws->getUpdatedAt()),
        ];

        if (in_array('private', $this->extend, true)) {
            // The subscription of a workspace reads only from inside it.
            $sub = Application::make(WorkspaceScope::class)?->isCurrent($ws)
                ? $ws->getSubscription()
                : null;

            $data += [
                'kind_review_required' => $ws->requiresKindReview(),
                'address' => $ws->getAddress(),
                'logo_url' => CompanyLogos::url($ws),
                // Its colour and its welcome, for every member (lot 6, palier 7, PR 5).
                'appearance' => $ws->getAppearance() + ['captions' => $ws->getCaptions() + Captions::DEFAULT],
                'webinar_defaults' => $ws->getWebinarDefaults(),
                // Who asked the questions left unanswered, shown to its creators or not (lot 7, PR 3).
                'assistant_show_names' => $ws->showsAssistantNames(),
                'is_eligible_for_trial' => $ws->isEligibleForTrial(),
                'is_eligible_for_free_plan' => $ws->isEligibleForFreePlan(),
                'subscription' => $sub
                    ? new SubscriptionResource($sub)
                    : null,
            ];
        }

        if (in_array('invitations', $this->extend, true)) {
            $data['invitations'] = $this->getInvitations();
        }

        if (in_array('user', $this->extend, true)) {
            $data['owner'] = (new UserResource($ws->getOwner()))->jsonSerialize()
                + (in_array('invitations', $this->extend, true) ? ['email' => $ws->getOwner()->getEmail()] : []);
            $data['users'] = $this->getUsers();
            $data['invitations'] ??= [];
        }

        return $data;
    }

    /**
     * @return array<array<string,mixed>>
     * @throws Exception
     */
    private function getUsers(): array
    {
        $users = [];

        foreach ($this->ws->getUsers() as $wu) {
            $users[] = (new UserResource($wu))->jsonSerialize()
                + ['role' => $this->ws->roleOf($wu)?->value]
                // Those who see the invitations manage the members.
                + (in_array('invitations', $this->extend, true) ? ['email' => $wu->getEmail()] : []);
        }

        return $users;
    }

    private function getInvitations(): array
    {
        $invitations = [];

        foreach ($this->ws->getInvitations() as $wi) {
            $invitation = new WorkspaceInvitationResource($wi);
            $invitations[] = $invitation;
        }

        return $invitations;
    }
}
