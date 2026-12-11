<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Domain\Entities\CouponEntity;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\Amount;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Code;
use Billing\Domain\ValueObjects\Count;
use Billing\Domain\ValueObjects\DiscountType;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\CurrencyCode;
use Tests\Support\Fixtures;
use Workspace\Domain\ValueObjects\Name;

/**
 * Two rules read across the workspaces while the orders and subscriptions of
 * the others are filtered: they rest on columns of the unfiltered parents.
 */
final class AcrossWorkspacesTest extends TestCase
{
    /** A use counts once its order is paid (CouponRepository::redeem, for every workspace): never for a cart. */
    public function testUnpaidOrdersOfEveryWorkspaceCountNoUse(): void
    {
        $coupon = new CouponEntity(
            new Title('Lancement'),
            new Code('LANCEMENT'),
            DiscountType::PERCENTAGE,
            new Amount(10),
            new Count(),
        );
        $plan = new PlanEntity(new Title('Plan'), new Price(5000), BillingCycle::MONTHLY);

        new OrderEntity(Fixtures::userAndWorkspace()[1], $plan, CurrencyCode::XOF, coupon: $coupon);
        new OrderEntity(Fixtures::userAndWorkspace()[1], $plan, CurrencyCode::XOF, coupon: $coupon);

        self::assertSame(0, $coupon->getRedemptionCount());
    }

    public function testTheFreePlanStaysOnePerOwner(): void
    {
        [$owner, $first] = Fixtures::userAndWorkspace();
        $second = $owner->createWorkspace(new Name('Seconde'));
        $free = new PlanEntity(new Title('Gratuit'), new Price(0), BillingCycle::MONTHLY);

        self::assertTrue($second->isEligibleForFreePlan());

        $first->subscribe(new SubscriptionEntity($first, $free->getSnapshot()));

        self::assertFalse($second->isEligibleForFreePlan());
        self::assertTrue($first->isEligibleForFreePlan());

        $first->removeSubscription();

        self::assertTrue($second->isEligibleForFreePlan());
    }
}
