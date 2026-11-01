<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Application;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use DateTimeImmutable;
use Easy\Container\Container;
use PHPUnit\Framework\TestCase;
use Presentation\Resources\Api\WorkspaceResource;
use Tests\Support\Fixtures;

final class WorkspaceUsageModeResourceTest extends TestCase
{
    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testSessionResourceClampsWindowAndPreservesUnlimitedAddonBalance(): void
    {
        $container = new Container();
        $container->set('option.billing.usage_mode', 'session');
        $container->set('option.billing.session_hours', 99);
        $container->set('option.billing.credits_per_currency', 2.5);
        $container->set('option.billing.currency', 'USD');
        new Application($container, true);

        [, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(null));

        $plan = new PlanEntity(
            new Title('Session plan'),
            new Price(1000),
            BillingCycle::MONTHLY
        );
        $plan->setCreditCount(new CreditCount(720));
        $workspace->subscribe(new SubscriptionEntity(
            $workspace,
            $plan->getSnapshot()
        ));
        $workspace->startUsageSession(new DateTimeImmutable('+1 hour'));
        $workspace->addUsageSessionCredits(new CreditCount(12));

        $payload = (new WorkspaceResource($workspace, ['private']))
            ->jsonSerialize();

        self::assertNull($payload['credit_balance']);
        self::assertSame('50.00', $payload['usage_session']['used_percent']);

        $workspace->setCreditCount(new CreditCount(5));
        $payload = (new WorkspaceResource($workspace, ['private']))
            ->jsonSerialize();

        self::assertSame(200.0, $payload['credit_balance']);
    }
}
