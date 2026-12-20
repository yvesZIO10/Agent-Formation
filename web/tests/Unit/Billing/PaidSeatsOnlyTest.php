<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Application\CommandHandlers\FulfillOrderCommandHandler;
use Billing\Application\Commands\FulfillOrderCommand;
use Billing\Application\Services\Credits;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Exceptions\InvalidOrderStateException;
use Billing\Domain\Repositories\CouponRepositoryInterface;
use Billing\Domain\Repositories\OrderRepositoryInterface;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\ExternalId;
use Billing\Domain\ValueObjects\PaymentGateway;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionProperty;
use Shared\Domain\ValueObjects\CurrencyCode;
use Tests\Support\Fixtures;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Seats bought at the prorata of the last days of a period never ride into the next one. */
final class PaidSeatsOnlyTest extends TestCase
{
    public function testAnEarlyRenewalKeepsTheSeatsItPaidFor(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $plan = new PlanEntity(new Title('Team'), new Price(25000), BillingCycle::MONTHLY);
        $previous = $this->subscribed($workspace, $plan);
        $previous->addSeats(8, 0);

        $renewal = $this->subscribed($workspace, $plan);
        $renewal->continueAfter($previous);

        self::assertSame(2, $renewal->seatsOf(true));
    }

    public function testSeatsPricedBeforeThePeriodWasExtendedAreRefused(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $subscription = $this->subscribed($workspace, new PlanEntity(new Title('Team'), new Price(25000), BillingCycle::MONTHLY));
        (new ReflectionProperty(SubscriptionEntity::class, 'paidUntil'))->setValue($subscription, new DateTimeImmutable('+1 day'));

        $this->handler()->handle(new FulfillOrderCommand($this->seats($subscription)));
        self::assertSame(5, $subscription->seatsOf(true), 'priced on the period it joins: added');

        $late = $this->seats($subscription);
        $subscription->extendPaidPeriod();
        try {
            $this->handler()->handle(new FulfillOrderCommand($late));
            self::fail('Seats paid for one day joined a whole new period.');
        } catch (InvalidOrderStateException) {
            self::assertSame(5, $subscription->seatsOf(true));
        }
    }

    private function seats(SubscriptionEntity $subscription): OrderEntity
    {
        $order = OrderEntity::forSeats($subscription, CurrencyCode::XOF, 3, 0);
        $order->pay(new PaymentGateway('paystack'), new ExternalId('ord-seats-' . $order->getId()));

        return $order;
    }

    private function subscribed(WorkspaceEntity $workspace, PlanEntity $plan): SubscriptionEntity
    {
        $order = new OrderEntity($workspace, $plan, CurrencyCode::XOF, null, null, 2);
        $order->pay(new PaymentGateway('paystack'), new ExternalId('ord-' . $order->getId()));
        $subscription = SubscriptionEntity::createFromOrder($order);
        $workspace->subscribe($subscription);
        $order->fulfill();

        return $subscription;
    }

    private function handler(): FulfillOrderCommandHandler
    {
        return new FulfillOrderCommandHandler(
            $this->createStub(OrderRepositoryInterface::class),
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(Credits::class),
            $this->createStub(CouponRepositoryInterface::class),
        );
    }
}
