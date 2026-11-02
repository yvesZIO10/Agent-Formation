<?php

declare(strict_types=1);

namespace Billing\Application\CommandHandlers;

use Billing\Application\Commands\CancelSubscriptionCommand;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Exceptions\SubscriptionNotFoundException;
use Billing\Domain\Repositories\SubscriptionRepositoryInterface;
use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Shared\Domain\ValueObjects\Id;

class CancelSubscriptionCommandHandler
{
    public function __construct(
        private SubscriptionRepositoryInterface $repo,
        private PaymentGatewayFactoryInterface $factory,
    ) {
    }

    /**
     * @throws SubscriptionNotFoundException
     */
    public function handle(CancelSubscriptionCommand $cmd): SubscriptionEntity
    {
        $sub = $cmd->subscription instanceof Id
            ? $this->repo->ofId($cmd->subscription)
            : $cmd->subscription;

        $workspace = $sub->getWorkspace();

        // The local cancellation is deliberately applied only after the
        // provider confirms a successful or already-completed cancellation.
        // Propagating provider/factory failures keeps billing reconciliation
        // visible and prevents a false local "cancelled" state.
        if ($sub->getPaymentGateway()->value) {
            $gateway = $this->factory->create(
                $sub->getPaymentGateway()->value
            );
            $gateway->cancelSubscription($sub->getExternalId()->value);
        }

        $sub->cancel();

        $activeSub = $workspace->getSubscription();

        if (
            !$activeSub
            || (string) $activeSub->getId()->getValue() !== (string) $sub->getId()->getValue()
        ) {
            // This is not the active subscription, so we can end it here
            $sub->end();
        }

        return $sub;
    }
}
