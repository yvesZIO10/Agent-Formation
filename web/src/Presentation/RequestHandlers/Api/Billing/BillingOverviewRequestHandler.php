<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Billing;

use Billing\Application\Services\CreatorMinutes;
use Billing\Application\Services\Credits;
use Easy\Container\Attributes\Inject;
use Learning\Application\ComposioConnector;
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
        private CreatorMinutes $minutes,
        private ComposioConnector $composio,
        private Credits $credits,
        #[Inject('option.billing.custom_credits.enabled')]
        private mixed $customEnabled = null,
        #[Inject('option.billing.credits_per_currency')]
        private mixed $creditsPerCurrency = null,
    ) {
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
        $minutes = $this->minutes->overview($ws);

        return new JsonResponse([
            'gateways' => $gateways,
            'subscription' => $subscription ? new SubscriptionResource($subscription) : null,
            'seats' => $this->seats($ws, $entitled),
            'minutes' => $this->minutes($ws, $entitled, $minutes),
            // The unified credit (décision du 06/12): the balance, and how it is recharged.
            'credits' => $this->credits->balance($ws) + [
                'custom_rate' => $this->customEnabled && (float) $this->creditsPerCurrency > 0 ? (float) $this->creditsPerCurrency : null,
            ],
            'usage' => [
                'members' => [
                    'used' => $usage['members'],
                    'cap' => $entitled ? Quota::MEMBERS->capOf($entitled) : 0,
                ],
                'storage_bytes' => [
                    'used' => $usage['storage_bytes'],
                    'cap' => $entitled ? Quota::STORAGE_BYTES->capOf($entitled) : 0,
                ],
                'video_seconds' => [
                    'used' => array_sum(array_column($minutes['members'], 'used_seconds')),
                    'cap' => $entitled ? Quota::VIDEO_SECONDS->capOf($entitled) : 0,
                ],
            ],
        ]);
    }

    /**
     * The minutes of each person who makes tutorials, and the minutes in
     * advance, as the usage page of Claude Team.
     *
     * @param array{credits:array<string,mixed>,members:array<string,array<string,mixed>>} $minutes
     * @return array<string,mixed>
     */
    private function minutes(WorkspaceEntity $ws, ?SubscriptionEntity $subscription, array $minutes): array
    {
        $plan = $subscription?->getPlan();
        $people = [];
        // The calls to the company's apps from the chat take from the same minutes (05/12): said apart.
        $calls = $this->composio->chatCallsByPerson($ws);
        foreach ([$ws->getOwner(), ...iterator_to_array($ws->getUsers(), false)] as $person) {
            if ($ws->roleOf($person)?->takesCreatorSeat() !== true) {
                continue;
            }
            $id = strtolower(bin2hex($person->getId()->getValue()->getBytes()));
            $people[] = [
                'id' => $person->getId(),
                'name' => trim($person->getFirstName()->value . ' ' . $person->getLastName()->value),
                'used_seconds' => $minutes['members'][$id]['used_seconds'] ?? 0,
                'credit_seconds' => $minutes['members'][$id]['credit_seconds'] ?? 0,
                'limit_seconds' => $minutes['members'][$id]['limit_seconds'] ?? null,
                'connector_calls' => $calls[$id] ?? 0,
            ];
        }

        return [
            'per_creator_seconds' => $plan?->getVideoMinutesCap() === null ? null : $plan->getVideoMinutesCap() * 60,
            'extra_minute_price' => $plan?->getExtraMinutePrice(),
            'credits' => $minutes['credits'],
            'people' => $people,
        ];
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
