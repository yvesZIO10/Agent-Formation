<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Application\Services\Credits;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Audit sécurité du 11/12: what an action costs past the balance is a debt, never written off (thirty answers started
 * at once on 0.01 credit were free, again after each small recharge), and the next 30 days pay it once.
 */
final class CreditDebtTest extends TestCase
{
    /** @var array<string,mixed> The company's row of `workspace_credit`, as the database keeps it. */
    private array $row = [];

    public function testAnAnswerStartedOnALastCentLeavesADebtThatBlocks(): void
    {
        $workspace = $this->company();
        $this->row = ['plan_used' => '100', 'window_end' => $this->windowEnd($workspace), 'credits' => '0.01', 'allocated' => '0'];
        $credits = $this->credits();

        $credits->consume($workspace, null, 'text', 50.0);

        self::assertEqualsWithDelta(-49.99, (float) $this->row['credits'], 1e-6, 'not written off');
        self::assertEqualsWithDelta(-49.99, $credits->balance($workspace)['available'], 1e-6, 'nothing new starts');
    }

    public function testTheNextThirtyDaysPayTheDebtOnce(): void
    {
        $workspace = $this->company();
        $this->row = ['plan_used' => '100', 'window_end' => '2020-01-01 00:00:00', 'credits' => '-30', 'allocated' => '0'];
        $credits = $this->credits();

        $credits->grant($workspace, 5.0, 'purchase');

        self::assertEqualsWithDelta(30.0, (float) $this->row['plan_used'], 1e-6, 'the debt, from the new credits');
        self::assertEqualsWithDelta(5.0, (float) $this->row['credits'], 1e-6);
        self::assertEqualsWithDelta(75.0, $credits->balance($workspace)['available'], 1e-6);

        $this->row['window_end'] = '2020-01-01 00:00:00';
        self::assertEqualsWithDelta(105.0, $credits->balance($workspace)['available'], 1e-6, 'paid once: the window after is whole');
    }

    private function credits(): Credits
    {
        $db = $this->createMock(Connection::class);
        $db->method('transactional')->willReturnCallback(static fn(\Closure $change): mixed => $change($db));
        $db->method('fetchAssociative')->willReturnCallback(fn(): array => $this->row);
        $db->method('executeStatement')->willReturnCallback(function (string $sql, array $params = []): int {
            if (str_starts_with($sql, 'UPDATE workspace_credit')) {
                [$this->row['plan_used'], $this->row['window_end'], $this->row['credits'], $this->row['allocated']] = $params;
            }

            return 1;
        });
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);

        return new Credits($em);
    }

    /** A company on a free plan of 100 credits each 30 days, one seat. */
    private function company(): WorkspaceEntity
    {
        $workspace = Fixtures::userAndWorkspace()[1];
        $plan = new PlanEntity(new Title('Plan'), new Price(0), BillingCycle::MONTHLY);
        $plan->setCredits(100, 0);
        $workspace->subscribe(new SubscriptionEntity($workspace, $plan->getSnapshot()));

        return $workspace;
    }

    private function windowEnd(WorkspaceEntity $workspace): string
    {
        return (string) $workspace->getEntitledSubscription()?->usageWindowEnd()->format('Y-m-d H:i:s');
    }
}
