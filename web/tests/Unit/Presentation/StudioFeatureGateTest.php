<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Billing\Domain\Entities\PlanSnapshotEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\PlanConfig;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Presentation\Services\StudioFeatureGate;
use Workspace\Domain\Entities\WorkspaceEntity;

final class StudioFeatureGateTest extends TestCase
{
    public function testAToolIsOpenOnlyWhereThePlatformAndThePlanBothOpenIt(): void
    {
        $gate = new StudioFeatureGate(['voice_isolator' => ['is_enabled' => true], 'imagine' => ['is_enabled' => false]]);
        $open = $this->workspace(['voice_isolator' => ['is_enabled' => true], 'imagine' => ['is_enabled' => true]]);
        $closed = $this->workspace(['voice_isolator' => ['is_enabled' => false]]);

        self::assertTrue($gate->allows($open, 'voice_isolator'));
        // The plan closes it: a direct call is refused, not only the page's button (r01).
        self::assertFalse($gate->allows($closed, 'voice_isolator'));
        // The platform closes it, whatever the plan says.
        self::assertFalse($gate->allows($open, 'imagine'));
        self::assertFalse($gate->allows($open, 'unknown'));

        $this->expectException(HttpException::class);
        $gate->assert($closed, 'voice_isolator');
    }

    private function workspace(array $config): WorkspaceEntity
    {
        $plan = $this->createMock(PlanSnapshotEntity::class);
        $plan->method('getConfig')->willReturn(new PlanConfig($config));
        $subscription = $this->createMock(SubscriptionEntity::class);
        $subscription->method('getPlan')->willReturn($plan);
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('getSubscription')->willReturn($subscription);

        return $workspace;
    }
}
