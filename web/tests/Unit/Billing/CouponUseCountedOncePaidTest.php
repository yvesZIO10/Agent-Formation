<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Application\CommandHandlers\FulfillOrderCommandHandler;
use Billing\Application\Commands\FulfillOrderCommand;
use Billing\Application\Services\Credits;
use Billing\Domain\Entities\CouponEntity;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Exceptions\InvalidCouponException;
use Billing\Domain\Repositories\CouponRepositoryInterface;
use Billing\Domain\Repositories\OrderRepositoryInterface;
use Billing\Domain\ValueObjects\Amount;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Code;
use Billing\Domain\ValueObjects\Count;
use Billing\Domain\ValueObjects\DiscountType;
use Billing\Domain\ValueObjects\ExternalId;
use Billing\Domain\ValueObjects\PaymentGateway;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Domain\ValueObjects\CurrencyCode;
use Tests\Support\Fixtures;

/** A coupon use counts once its order is paid, once per company, never for an estimate. */
final class CouponUseCountedOncePaidTest extends TestCase
{
    public function testAnEstimateCountsNoUse(): void
    {
        $coupon = $this->coupon();

        $this->order($coupon);
        $this->order($coupon);

        self::assertSame(0, $coupon->getRedemptionCount());
    }

    public function testAnOrderPaidWithoutMoneyPastTheLimitIsRefused(): void
    {
        $order = $this->order($this->coupon());
        $order->pay();

        $this->expectException(InvalidCouponException::class);
        try {
            $this->handler(usedByTheCompany: 0, redeemed: false)->handle(new FulfillOrderCommand($order));
        } finally {
            self::assertFalse($order->isFulfilled());
        }
    }

    public function testACompanyUsesACouponOnce(): void
    {
        $order = $this->order($this->coupon());
        $order->pay(new PaymentGateway('paystack'), new ExternalId('ord-second'));

        $this->expectException(InvalidCouponException::class);
        try {
            $this->handler(usedByTheCompany: 1, redeemed: true)->handle(new FulfillOrderCommand($order));
        } finally {
            self::assertFalse($order->isFulfilled());
        }
    }

    public function testAnOrderPaidWithMoneyKeepsThePriceItWasOffered(): void
    {
        $order = $this->order($this->coupon());
        $order->pay(new PaymentGateway('paystack'), new ExternalId('ord-paid'));

        $this->handler(usedByTheCompany: 0, redeemed: false)->handle(new FulfillOrderCommand($order));

        self::assertTrue($order->isFulfilled());
    }

    private function coupon(): CouponEntity
    {
        $coupon = new CouponEntity(new Title('Bienvenue'), new Code('BIENVENUE'), DiscountType::PERCENTAGE, new Amount(5000), new Count());
        $coupon->setRedemptionLimit(new Count(1));

        return $coupon;
    }

    private function order(CouponEntity $coupon): OrderEntity
    {
        [, $workspace] = Fixtures::userAndWorkspace();

        return new OrderEntity($workspace, new PlanEntity(new Title('Team'), new Price(25000), BillingCycle::MONTHLY), CurrencyCode::XOF, null, $coupon);
    }

    private function handler(int $usedByTheCompany, bool $redeemed): FulfillOrderCommandHandler
    {
        $orders = $this->createMock(OrderRepositoryInterface::class);
        foreach (['filterByWorkspace', 'filterByCoupon', 'filterByStatus'] as $filter) {
            $orders->method($filter)->willReturnSelf();
        }
        $orders->method('count')->willReturn($usedByTheCompany);
        $coupons = $this->createMock(CouponRepositoryInterface::class);
        $coupons->method('redeem')->willReturn($redeemed);

        return new FulfillOrderCommandHandler(
            $orders,
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(Credits::class),
            $coupons,
        );
    }
}
