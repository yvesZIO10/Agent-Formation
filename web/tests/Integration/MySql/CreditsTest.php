<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Application\Services\Credits;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Exceptions\InsufficientCreditsException;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Status;
use Billing\Domain\ValueObjects\Title;
use Doctrine\DBAL\ParameterType;
use Psr\Http\Message\ResponseInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The unified credit of a company, as in Avatawork (décision du 06/12): the plan's credits of the 30 days first, then
 * the added credits; reserved then settled; refused before the action; an overspend is a debt; journaled.
 */
final class CreditsTest extends PaystackTestCase
{
    private Company $c;

    public function testAdjustmentRetryIsAppliedOnce(): void
    {
        $before = $this->balance()['available'];
        foreach ([true, false] as $expected) {
            self::assertSame($expected, $this->credits()->grant($this->workspace(), 17, 'admin_adjustment', str_repeat('x', 64), null, 'nova'));
        }
        self::assertSame($before + 17, $this->balance()['available']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->company('credits');
        // 100 credits per Creator seat every 30 days; the company is not bought by the seat, so one seat.
        $this->connection()->executeStatement(
            'UPDATE plan_snapshot SET creator_credits = 100 WHERE id = ?',
            [$this->c->subscription->getPlan()->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        $this->em()->clear();
    }

    public function testThePlanGivesItsCreditsAgainEvery30Days(): void
    {
        $this->credits()->consume($this->workspace(), $this->c->creator, 'chat', 30);
        self::assertSame(70.0, $this->balance()['included']);

        // The window of the 30 days ends: the plan's credits are back to full, nothing carried over.
        $this->connection()->executeStatement("UPDATE workspace_credit SET window_end = '2020-01-01 00:00:00'");
        self::assertSame(100.0, $this->balance()['included']);
        self::assertSame(100.0, $this->balance()['available']);
        self::assertIsInt($this->balance()['renews_at'], 'a Unix timestamp, as dateOf() reads it');
    }

    public function testThePlanPaysFirstThenTheAddedCredits(): void
    {
        $this->credits()->grant($this->workspace(), 50, 'purchase');
        $this->credits()->consume($this->workspace(), $this->c->creator, 'film', 120);

        $balance = $this->balance();
        self::assertSame([0.0, 30.0, 30.0], [$balance['included'], $balance['added'], $balance['available']]);
    }

    public function testNothingCoversItTheActionIsRefusedBeforeAndNothingIsTaken(): void
    {
        $this->credits()->consume($this->workspace(), $this->c->creator, 'chat', 100);

        try {
            $this->credits()->assertCanConsume($this->workspace());
            self::fail('an empty credit lets nothing start');
        } catch (InsufficientCreditsException $refused) {
            self::assertSame(0.0, $refused->available);
        }
        $this->credits()->assertCanConsume($this->workspace(), 0.0); // free by the founder's choice

        $this->credits()->grant($this->workspace(), 10, 'purchase');
        $this->expectException(InsufficientCreditsException::class);
        try {
            $this->credits()->reserve($this->workspace(), 11);
        } finally {
            self::assertSame([0.0, 10.0], [$this->balance()['allocated'], $this->balance()['available']], 'nothing reserved');
        }
    }

    public function testALongActionReservesThenSettlesItsRealPrice(): void
    {
        $this->credits()->reserve($this->workspace(), 80);
        self::assertSame(20.0, $this->balance()['available']);
        $this->expectRefusal(fn() => $this->credits()->reserve($this->workspace(), 21));

        $this->credits()->consume($this->workspace(), $this->c->creator, 'film', 50, 'film-1', reserved: 80);
        self::assertSame([0.0, 50.0], [$this->balance()['allocated'], $this->balance()['available']]);

        // Ours to fail: the whole reservation comes back.
        $this->credits()->reserve($this->workspace(), 40);
        $this->credits()->release($this->workspace(), 40);
        self::assertSame(50.0, $this->balance()['available']);
    }

    public function testAnOverspendIsADebtNeverWrittenOffThatBlocksUntilPaidOnce(): void
    {
        // Audit sécurité du 11/12: written off, answers started at once on a last cent were free.
        $this->credits()->consume($this->workspace(), $this->c->creator, 'film', 130);
        self::assertSame(-30.0, $this->balance()['available']);
        $this->expectRefusal(fn() => $this->credits()->assertCanConsume($this->workspace()));

        $this->credits()->grant($this->workspace(), 10, 'purchase');
        self::assertSame(-20.0, $this->balance()['available'], 'a recharge pays the debt first');

        // The next 30 days pay the rest with their credits, once: the window after is whole again.
        $this->connection()->executeStatement("UPDATE workspace_credit SET window_end = '2020-01-01 00:00:00'");
        $this->credits()->grant($this->workspace(), 5, 'purchase');
        self::assertSame(85.0, $this->balance()['available']);
        $this->connection()->executeStatement("UPDATE workspace_credit SET window_end = '2020-01-01 00:00:00'");
        self::assertSame(105.0, $this->balance()['available']);
    }

    public function testAddedCreditsAreLockedWithoutASubscription(): void
    {
        $this->credits()->grant($this->workspace(), 50, 'purchase');
        $this->connection()->executeStatement(
            'UPDATE subscription SET ended_at = NOW() WHERE id = ?',
            [$this->c->subscription->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );

        $balance = $this->balance();
        self::assertSame([50.0, 0.0], [$balance['added'], $balance['available']], 'kept, but not usable');
    }

    public function testEveryDebitIsJournaledWithWhoSpentIt(): void
    {
        $this->credits()->consume($this->workspace(), $this->c->creator, 'voiceover', 12.5, 'asset-1');
        $this->credits()->grant($this->workspace(), 20, 'purchase', 'order-1');

        $rows = $this->connection()->fetchAllAssociative(
            'SELECT LOWER(HEX(user_id)) user, kind, reference, amount FROM credit_entry WHERE workspace_id = ? ORDER BY amount',
            [$this->c->workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        self::assertSame(['voiceover', 'asset-1', -12.5], [$rows[0]['kind'], $rows[0]['reference'], (float) $rows[0]['amount']]);
        self::assertSame(bin2hex($this->c->creator->getId()->getValue()->getBytes()), $rows[0]['user']);
        self::assertSame(['purchase', 20.0, null], [$rows[1]['kind'], (float) $rows[1]['amount'], $rows[1]['user']]);
    }

    public function testTheOwnerBuysAPackPaidThenAdded(): void
    {
        $pack = $this->pack(25000, 2500);

        $response = $this->asOwner('POST', '/api/billing/topup', ['pack' => $pack]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $sent = $this->requestsTo('/transaction/initialize')[0]['body'];
        self::assertSame(25000 * 100, $sent['amount'], 'the price of the pack, in subunits');
        self::assertEquals(0, $this->overview()['credits']['added'], 'not paid: not there');

        $this->transaction($sent['reference'], 'success', $sent['amount']);
        self::assertSame(200, $this->webhook($this->chargeSuccess($sent['reference']))->getStatusCode());

        $overview = $this->overview();
        self::assertEquals(2500, $overview['credits']['added']);
        self::assertSame((string) $this->c->subscription->getId(), $overview['subscription']['id'], 'the subscription stays');
    }

    public function testAPackIsNoSubscriptionAndAnyAmountNeedsTheFoundersRate(): void
    {
        $pack = $this->pack(5000, 500);

        $checkout = $this->asOwner('POST', '/api/billing/checkout', ['id' => $pack, 'gateway' => 'paystack']);
        self::assertSame(422, $checkout->getStatusCode(), (string) $checkout->getBody());

        $custom = $this->asOwner('POST', '/api/billing/topup', ['amount' => 5000]);
        self::assertSame(409, $custom->getStatusCode(), (string) $custom->getBody());
        self::assertNull($this->overview()['credits']['custom_rate']);
    }

    public function testAnyAmountIsBoughtAtTheOneRateOfCostsAndCredits(): void
    {
        // 100 credits a dollar, 700 francs a dollar: a credit is 7 F, for the plans as for any amount (audit du 06/12).
        $this->rebuildWithRates(new \Billing\Application\Services\CreditRates(
            $this->em(),
            $this->service(\Ai\Application\AiModels::class),
            $this->service(\Ai\Infrastructure\OpenRouterCatalog::class),
            100,
            20,
            700,
            customEnabled: '1',
        ));
        try {
            self::assertEqualsWithDelta(100 / 700, $this->overview()['credits']['custom_rate'], 1e-9);
            $response = $this->asOwner('POST', '/api/billing/topup', ['amount' => 7000]);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            $sent = $this->requestsTo('/transaction/initialize')[0]['body'];
            $this->transaction($sent['reference'], 'success', $sent['amount']);
            $this->webhook($this->chargeSuccess($sent['reference']));
            self::assertEqualsWithDelta(1000, $this->overview()['credits']['added'], 1e-6, '7 000 F at 7 F a credit');
        } finally {
            $this->rebuildWithRates(null);
        }
    }

    public function testOnlyTheOwnerRecharges(): void
    {
        $pack = $this->pack(5000, 500);

        $response = $this->request('POST', '/api/billing/topup', $this->c->admin, ['pack' => $pack], ['X-Workspace-Id' => $this->c->id()]);
        self::assertSame(403, $response->getStatusCode());
    }

    private function pack(int $price, int $credits): string
    {
        $plan = new PlanEntity(new Title("Pack $credits"), new Price($price), BillingCycle::ONE_TIME);
        $plan->setCredits($credits, 0);
        $plan->setStatus(Status::ACTIVE);
        $this->em()->persist($plan);
        $this->em()->persist($plan->getSnapshot());
        $this->em()->flush();

        return (string) $plan->getId();
    }

    private function expectRefusal(callable $action): void
    {
        try {
            $action();
            self::fail('refused');
        } catch (InsufficientCreditsException) {
            self::assertTrue(true);
        }
    }

    /** @return array<string,mixed> */
    private function balance(): array
    {
        return $this->credits()->balance($this->workspace());
    }

    /** @return array<string,mixed> */
    private function overview(): array
    {
        $this->em()->clear();

        return $this->json($this->asOwner('GET', '/api/billing/overview'));
    }

    /** @param array<string,mixed> $body */
    private function asOwner(string $method, string $path, array $body = []): ResponseInterface
    {
        return $this->request($method, $path, $this->c->owner, $body, ['X-Workspace-Id' => $this->c->id()]);
    }

    private function workspace(): WorkspaceEntity
    {
        $this->em()->clear();

        return $this->em()->find(WorkspaceEntity::class, $this->c->workspace->getId());
    }

    /**
     * The container keeps what it built: the rates, and the two handlers that hold them, are built again with
     * these rates, or as the options say when null.
     */
    private function rebuildWithRates(?\Billing\Application\Services\CreditRates $rates): void
    {
        $container = $this->service(\Easy\Container\Container::class);
        $bag = (new \ReflectionProperty($container, 'bag'))->getValue($container);
        $built = [
            \Billing\Application\Services\CreditRates::class,
            \Presentation\RequestHandlers\Api\Billing\BillingOverviewRequestHandler::class,
            \Presentation\RequestHandlers\Api\Billing\TopUpRequestHandler::class,
        ];
        $resolved = new \ReflectionProperty($bag, 'resolved');
        $resolved->setValue($bag, array_diff_key($resolved->getValue($bag), array_flip($built)));
        $container->set(\Billing\Application\Services\CreditRates::class, $rates);
    }

    private function credits(): Credits
    {
        return $this->service(Credits::class);
    }
}
