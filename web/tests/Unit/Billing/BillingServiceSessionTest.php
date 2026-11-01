<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Ai\Domain\Exceptions\InsufficientCreditsException;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Services\BillingService;
use Billing\Domain\Services\ByokCreditEligibility;
use Billing\Domain\Services\UsageWindowService;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Tests\Support\Fixtures;
use Workspace\Domain\Entities\WorkspaceEntity;

final class BillingServiceSessionTest extends TestCase
{
    public function testConsumptionCrossingSessionCapUsesAddonForRemainder(): void
    {
        $workspace = $this->sessionWorkspace(20, 7);
        $service = $this->service();

        $service->consume($workspace, new CreditCount(3));

        self::assertSame(8.0, (float) $workspace->getUsageSessionCredits()->value);
        self::assertSame(1.0, (float) $workspace->getSubscription()->getUsageCount()->value);
        self::assertSame(18.0, (float) $workspace->getCreditCount()->value);
    }

    public function testConsumptionEndingAtCapDoesNotTouchAddonCredits(): void
    {
        $workspace = $this->sessionWorkspace(20, 7);

        $this->service()->consume($workspace, new CreditCount(1));

        self::assertSame(8.0, (float) $workspace->getUsageSessionCredits()->value);
        self::assertSame(20.0, (float) $workspace->getCreditCount()->value);
    }

    public function testReservationCannotUseSubscriptionCreditsBeyondSessionCap(): void
    {
        $workspace = $this->sessionWorkspace(2, 7);

        $this->expectException(InsufficientCreditsException::class);
        $this->service()->reserve($workspace, new CreditCount(4));
    }

    public function testUnlimitedAddonAllowsReservationPastSessionCap(): void
    {
        $workspace = $this->sessionWorkspace(null, 8);

        $this->service()->reserve($workspace, new CreditCount(100));

        self::assertSame(100.0, (float) $workspace->getAllocatedCreditCount()->value);
    }

    private function service(): BillingService
    {
        $byok = $this->createStub(ByokCreditEligibility::class);
        $byok->method('willDeductCredits')->willReturn(true);

        return new BillingService(
            new UsageWindowService(6),
            $byok,
            $this->createStub(EventDispatcherInterface::class),
            'session',
            false
        );
    }

    private function sessionWorkspace(?float $addon, float $used): WorkspaceEntity
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount($addon));

        $plan = new PlanEntity(
            new Title('Session plan'),
            new Price(1000),
            BillingCycle::MONTHLY
        );
        $plan->setCreditCount(new CreditCount(1000));
        $workspace->subscribe(new SubscriptionEntity($workspace, $plan->getSnapshot()));
        $workspace->startUsageSession(new DateTimeImmutable('+1 hour'));
        $workspace->addUsageSessionCredits(new CreditCount($used));

        return $workspace;
    }
}
