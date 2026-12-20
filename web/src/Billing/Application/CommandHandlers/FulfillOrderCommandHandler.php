<?php

declare(strict_types=1);

namespace Billing\Application\CommandHandlers;

use Billing\Application\Commands\FulfillOrderCommand;
use Billing\Application\Services\Credits;
use Billing\Domain\Entities\CouponEntity;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Events\OrderFulfilledEvent;
use Billing\Domain\Events\SubscriptionCreatedEvent;
use Billing\Domain\Exceptions\AlreadyFulfilledException;
use Billing\Domain\Exceptions\CouponVoidType;
use Billing\Domain\Exceptions\InvalidCouponException;
use Billing\Domain\Exceptions\OrderNotFoundException;
use Billing\Domain\Exceptions\InvalidOrderStateException;
use Billing\Domain\Repositories\CouponRepositoryInterface;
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
        private Credits $credits,
        private CouponRepositoryInterface $coupons,
        #[Inject('option.billing.trial_without_payment')]
        private ?bool $trialWithoutPayment = null,
    ) {
    }

    /**
     * @throws OrderNotFoundException
     * @throws InvalidOrderStateException
     * @throws InvalidCouponException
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
            // Seats added during the period: they join the subscription, paid, at once. Priced at the prorata of
            // the days left, they are refused on a period extended or replaced since, where they cost more.
            if ($previous === null || $order->getSubtotal()->value < $order->seatsPriceOn($previous)) {
                throw new InvalidOrderStateException($order, OrderStatus::COMPLETED);
            }
            $previous->addSeats($order->getCreatorSeats(), $order->getLearnerSeats());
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

        $coupon = $order->getCoupon();
        if ($coupon !== null) {
            $this->redeem($order, $coupon);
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

    /**
     * A coupon counts here, once its order is paid, in the transaction that fulfils it. Once per workspace: a
     * second order prepared before the first was paid is refused too. Never past its limit for an order that cost
     * nothing; paid with money, an order whose last use was taken meanwhile keeps the price it was offered.
     *
     * @throws InvalidCouponException
     */
    private function redeem(OrderEntity $order, CouponEntity $coupon): void
    {
        $used = $this->repo->filterByWorkspace($order->getWorkspace())->filterByCoupon($coupon)
            ->filterByStatus(OrderStatus::COMPLETED)->count() > 0;

        if ($used || (!$this->coupons->redeem($coupon) && $order->getExternalId()->value === null)) {
            throw new InvalidCouponException($coupon, CouponVoidType::REDEMPTION_LIMIT);
        }
    }
}
