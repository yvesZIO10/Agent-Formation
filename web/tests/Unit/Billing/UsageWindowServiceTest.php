<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Services\UsageWindowService;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

final class UsageWindowServiceTest extends TestCase
{
    public function testSixHourCapIsProportionalToMonthlyCredits(): void
    {
        $plan = new PlanEntity(new Title('Session plan'), new Price(1000), BillingCycle::MONTHLY);
        $plan->setCreditCount(new CreditCount(1000));

        self::assertSame(8.0, (new UsageWindowService(6))->capCredits($plan));
    }

    public function testExpiredSessionIsClearedWithoutTouchingAddonCredits(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $workspace->startUsageSession(new DateTimeImmutable('-1 minute'));
        $workspace->addUsageSessionCredits(new CreditCount(25));

        self::assertNull($workspace->getUsageSessionResetsAt());
        self::assertSame(0.0, (float) $workspace->getUsageSessionCredits()->value);
        self::assertSame(1000.0, (float) $workspace->getCreditCount()->value);
    }

    public function testSessionHoursMustRemainWithinOneDay(): void
    {
        $plan = new PlanEntity(new Title('Session plan'), new Price(1000), BillingCycle::MONTHLY);
        $plan->setCreditCount(new CreditCount(1000));

        $this->expectException(DomainException::class);
        (new UsageWindowService())->capCredits($plan, 25);
    }

    public function testRemainingCreditsNeverDropBelowZero(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $plan = new PlanEntity(new Title('Session plan'), new Price(1000), BillingCycle::MONTHLY);
        $plan->setCreditCount(new CreditCount(1000));
        $workspace->subscribe(new \Billing\Domain\Entities\SubscriptionEntity(
            $workspace,
            $plan->getSnapshot()
        ));
        $workspace->startUsageSession(new DateTimeImmutable('+1 hour'));
        $workspace->addUsageSessionCredits(new CreditCount(10));

        $service = new UsageWindowService(6);

        self::assertSame(0.0, $service->remainingCreditsForWorkspace($workspace));
        self::assertTrue($service->isSessionCapReached($workspace));
    }
}
