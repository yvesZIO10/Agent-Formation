<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Billing;

use Billing\Application\Services\CreditRates;
use Billing\Application\Services\Credits;
use Billing\Application\Services\QuotaService;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\Quota;
use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Resources\Api\SubscriptionResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** What the subscription screen shows beyond the plans and the orders. */
#[Route(path: '/overview', method: RequestMethod::GET)]
class BillingOverviewRequestHandler extends BillingApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private PaymentGatewayFactoryInterface $gateways,
        private QuotaService $quotas,
        private Credits $credits,
        private CreditRates $rates,
    ) {
    }

    /** @return list<array{id:string,name:string,email:?string,role:string,cap:?float}> */
    private function caps(WorkspaceEntity $ws): array
    {
        $caps = $this->credits->caps($ws);
        $members = [];
        foreach ($ws->getUsers() as $member) {
            $id = (string) $member->getId()->getValue();
            $members[] = [
                'id' => $id,
                'name' => trim((string) $member->getFirstName()->value . ' ' . (string) $member->getLastName()->value),
                'email' => $member->getEmail()?->value,
                'role' => $ws->roleOf($member)?->value ?? 'learner',
                'cap' => $caps[$id] ?? null,
            ];
        }

        return $members;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $ws = $this->ac->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $user,
            $request->getAttribute(WorkspaceEntity::class)
        );

        $gateways = [];
        foreach ($this->gateways as $key => $gateway) {
            if ($gateway->isEnabled()) {
                $gateways[] = $key;
            }
        }

        $subscription = $ws->getSubscription();
        $entitled = $ws->getEntitledSubscription();
        $usage = $this->quotas->usage($ws);
        $ownerCredits = $this->credits->ownerOverview($ws, 20);

        return new JsonResponse([
            'gateways' => $gateways,
            'subscription' => $subscription ? new SubscriptionResource($subscription) : null,
            'seats' => $this->seats($ws, $entitled),
            // The unified credit (décision du 06/12): the balance, cycle pacing, and how it is recharged.
            'credits' => $this->credits->balance($ws) + [
                'custom_rate' => $this->rates->customRate(),
                'plan_used' => $ownerCredits['plan_used'],
                'plan_pct' => $ownerCredits['plan_pct'],
                'spent_cycle_total' => $ownerCredits['spent_cycle_total'],
                'spent_today' => $ownerCredits['spent_today'],
                'added_cycle' => $ownerCredits['added_cycle'],
                'cycle' => $ownerCredits['cycle'],
                'kinds' => $ownerCredits['kinds'],
                'ledger' => $ownerCredits['ledger'],
            ],
            // Crédit unifié, PR 4: who spent what in the current 30 days.
            'spent' => $this->credits->spent($ws),
            // PR 4b: every member, with the cap the owner set (null: none), plus optional default learner cap.
            'caps' => $this->caps($ws),
            'default_learner_cap' => $this->credits->defaultLearnerCap($ws),
            'usage' => [
                'members' => [
                    'used' => $usage['members'],
                    'cap' => $entitled ? Quota::MEMBERS->capOf($entitled) : 0,
                ],
                'storage_bytes' => [
                    'used' => $usage['storage_bytes'],
                    'cap' => $entitled ? Quota::STORAGE_BYTES->capOf($entitled) : 0,
                ],
            ],
        ], headers: ['Cache-Control' => 'no-store, private']);
    }

    /**
     * The seats as Claude Team shows them: bought, taken, from the next
     * renewal on, what one more costs now, and the next charge.
     *
     * @return array<string,mixed>
     */
    private function seats(WorkspaceEntity $ws, ?SubscriptionEntity $subscription): array
    {
        $plan = $subscription?->getPlan();
        $type = static fn(bool $creator): array => [
            'bought' => $subscription?->seatsOf($creator),
            'taken' => $ws->seatsTaken($creator),
            'next' => $subscription?->nextSeatsOf($creator),
            'price' => $plan === null ? null : ($creator ? $plan->getPrice()->value : $plan->getLearnerSeatPrice()),
            'prorata' => $plan === null ? null : $subscription->prorataOf($creator ? $plan->getPrice()->value : $plan->getLearnerSeatPrice()),
        ];

        return [
            'by_seat' => $subscription?->isBoughtBySeat() ?? false,
            'creator' => $type(true),
            'learner' => $type(false),
            'next_charge' => $subscription !== null && $subscription->getNextBillingAt() !== null && $subscription->getOrder() !== null
                ? OrderEntity::renewalOf($subscription)->getTotalPrice()->value
                : null,
        ];
    }
}
