<?php

declare(strict_types=1);

namespace Billing\Application\CommandHandlers;

use Billing\Application\Commands\FulfillOrderCommand;
use Billing\Application\Services\CreatorMinutes;
use Billing\Application\Services\Credits;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Events\OrderFulfilledEvent;
use Billing\Domain\Events\SubscriptionCreatedEvent;
use Billing\Domain\Exceptions\AlreadyFulfilledException;
use Billing\Domain\Exceptions\OrderNotFoundException;
use Billing\Domain\Exceptions\InvalidOrderStateException;
use Billing\Domain\Repositories\OrderRepositoryInterface;
use Billing\Domain\ValueObjects\OrderStatus;
use DateTimeImmutable;
use Easy\Container\Attributes\Inject;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Domain\ValueObjects\Id;

class FulfillOrderCommandHandler
{
    public function __construct(
        private OrderRepositoryInterface $repo,
        private EventDispatcherInterface $dispatcher,
        private CreatorMinutes $minutes,
        private Credits $credits,
        #[Inject('option.billing.trial_without_payment')]
        private ?bool $trialWithoutPayment = null,
    ) {
    }

    /**
     * @throws OrderNotFoundException
     * @throws InvalidOrderStateException
     */
    public function handle(FulfillOrderCommand $cmd): SubscriptionEntity
    {
        $order = $cmd->order instanceof Id
            ? $this->repo->ofId($cmd->order) : $cmd->order;

        // Fulfillment is a paid-only, exactly-once transition. Checking before
        // the subscription is changed prevents a replay from granting the
        // product and only then discovering that the order was completed.
        if ($order->isFulfilled()) {
            throw new AlreadyFulfilledException($order);
        }

        if (!$order->isPaid()) {
            throw new InvalidOrderStateException(
                $order,
                OrderStatus::COMPLETED
            );
        }

        $ws = $order->getWorkspace();
        $previous = $ws->getSubscription();

        if ($order->isForSeats()) {
            // Seats added during the period: they join the subscription, paid, at once.
            if ($previous === null) {
                throw new InvalidOrderStateException($order, OrderStatus::COMPLETED);
            }
            $previous->addSeats($order->getCreatorSeats(), $order->getLearnerSeats());
            $order->fulfill();
            $this->dispatcher->dispatch(new OrderFulfilledEvent($order));

            return $previous;
        }

        if ($order->isForCredits()) {
            // Minutes bought in advance: valid 12 months from now, never refunded.
            if ($previous === null) {
                throw new InvalidOrderStateException($order, OrderStatus::COMPLETED);
            }
            $this->minutes->grant($ws, $order->getMinutes() * 60, $order->getId());
            $order->fulfill();
            $this->dispatcher->dispatch(new OrderFulfilledEvent($order));

            return $previous;
        }

        if ($order->isForTopUp()) {
            // Credits bought once: added to the company's, they do not expire.
            if ($previous === null) {
                throw new InvalidOrderStateException($order, OrderStatus::COMPLETED);
            }
            $this->credits->grant($ws, $order->getCredits(), 'purchase', $order->getId()->getValue()->toString());
            $order->fulfill();
            $this->dispatcher->dispatch(new OrderFulfilledEvent($order));

            return $previous;
        }

        $subs = SubscriptionEntity::createFromOrder($order);
        if (
            $previous !== null
            && $previous->getPaidUntil() > new DateTimeImmutable()
            && $previous->getPlan()->getPlan() !== null
            && $previous->getPlan()->getPlan() === $order->getPlan()->getPlan()
        ) {
            // Paying a prepaid period early, the mobile money renewal.
            $subs->continueAfter($previous);
        }
        $ws->subscribe($subs);
        $order->fulfill();

        // Dispatch event
        $event = new OrderFulfilledEvent($order);
        $this->dispatcher->dispatch($event);

        if (
            $this->trialWithoutPayment
            && $order->getTrialPeriodDays()->value > 0
        ) {
            $subs->cancel();
        }

        // Dispatch event
        $event = new SubscriptionCreatedEvent($subs);
        $this->dispatcher->dispatch($event);

        return $subs;
    }
}
