<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Application;
use Exception;
use JsonSerializable;
use Presentation\Resources\DateTimeResource;
use Symfony\Component\Intl\Currencies;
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
            // What this workspace calls its teams (« BU »…), « Team » by default (trou n°7).
            'team_labels' => [
                'singular' => $ws->getTeamLabels()['singular'] ?? p__('input-value', 'Team'),
                'plural' => $ws->getTeamLabels()['plural'] ?? p__('input-value', 'Teams'),
                'custom' => $ws->getTeamLabels()['singular'] !== null,
            ],
            'created_at' => new DateTimeResource($ws->getCreatedAt()),
            'updated_at' => new DateTimeResource($ws->getUpdatedAt()),
        ];

        if (in_array('private', $this->extend, true)) {
            $configuredMode = (string) Application::make(
                'option.billing.usage_mode',
                'unpaced'
            );
            $mode = $configuredMode === 'session' ? 'session' : 'unpaced';
            $hours = min(
                24,
                max(
                    1,
                    (int) Application::make(
                        'option.billing.session_hours',
                        6
                    )
                )
            );
            $sub = $ws->getSubscription();

            $data += [
                'kind_review_required' => $ws->requiresKindReview(),
                'knowledge_actions' => [
                    'configure' => $ws->isShared(),
                    'link_sharepoint' => $ws->isShared(),
                ],
                'address' => $ws->getAddress(),
                'is_eligible_for_trial' => $ws->isEligibleForTrial(),
                'is_eligible_for_free_plan' => $ws->isEligibleForFreePlan(),
                'credit_count' => $ws->getCreditCount(),
                'total_credit_count' => $ws->getTotalCreditCount(),
                // Ce qu'il reste du cycle, en pourcentage. Un pourcentage n'est
                // pas un prix : il prévient avant le mur sans mettre un montant
                // devant quelqu'un qui ne sait pas ce que vaut un crédit. Null
                // quand rien ne plafonne, donc rien à annoncer.
                'credit_left_percent' => self::creditLeftPercent($ws),
                'subscription' => $sub
                    ? new SubscriptionResource($sub)
                    : null,
                'usage_session' => $this->getUsageSession($mode, $hours),
                'byok' => [
                    'openai' => [
                        'configured' => $ws->getOpenaiApiKey()->isConfigured(),
                    ],
                    'anthropic' => [
                        'configured' => $ws->getAnthropicApiKey()->isConfigured(),
                    ],
                ],
            ];

            if ($mode === 'session') {
                $rate = (float) Application::make(
                    'option.billing.credits_per_currency',
                    1
                );
                $rate = is_finite($rate) && $rate > 0 ? $rate : 1.0;
                $currencyCode = (string) Application::make(
                    'option.billing.currency',
                    'USD'
                );
                $fractionDigits = Currencies::getFractionDigits($currencyCode);
                $addonCredits = $ws->getCreditCount()->value;
                $data['credit_balance'] = $addonCredits === null
                    ? null
                    : ((float) $addonCredits / $rate)
                        * (10 ** $fractionDigits);
            }
        }

        if (in_array('invitations', $this->extend, true)) {
            $data['invitations'] = $this->getInvitations();
        }

        if (in_array('user', $this->extend, true)) {
            $data['owner'] = new UserResource($ws->getOwner());
            $data['users'] = $this->getUsers();
        }

        return $data;
    }

    /**
     * @return array<UserResource>
     * @throws Exception
     */
    /** La part du cycle encore disponible, ou null quand il n'y a pas de cycle. */
    private static function creditLeftPercent(WorkspaceEntity $ws): ?int
    {
        $allowance = $ws->getSubscription()?->getPlan()->getCreditCount()->value;
        $left = $ws->getTotalCreditCount()->value;
        if ($allowance === null || $left === null || (float) $allowance <= 0) { return null; }

        // Des crédits achetés en plus repoussent le mur : ils tiennent le
        // pourcentage en haut plutôt que de le faire dépasser cent.
        return (int) min(100, max(0, round((float) $left * 100 / (float) $allowance)));
    }

    private function getUsers(): array
    {
        $users = [];

        foreach ($this->ws->getUsers() as $wu) {
            $user = new UserResource($wu);
            $users[] = $user;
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

    private function getUsageSession(string $mode, int $hours): ?array
    {
        if ($mode !== 'session') {
            return null;
        }

        $cap = null;
        $percentage = 0;
        $used = $this->ws->getUsageSessionCredits()->value;

        $sub = $this->ws->getSubscription();
        if ($sub) {
            $plan = $sub->getPlan();
            $monthlyCredits = $plan->getCreditCount()->value;

            if ($monthlyCredits !== null) {
                $cap = (int) floor((float) $monthlyCredits * $hours / (24 * 30));
                $cap = max(1, $cap);
            }
        }

        if ($cap !== null && $used !== null) {
            $percentage = min(100, ((float) $used / $cap) * 100);
        }

        return [
            'resets_at' => new DateTimeResource($this->ws->getUsageSessionResetsAt()),
            'used_percent' => number_format($percentage, 2),
        ];
    }
}
