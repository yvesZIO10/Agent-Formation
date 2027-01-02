<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PaymentGateway;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Billing\Infrastructure\Payments\Paystack\Paystack;
use Cron\Domain\Events\CronEvent;
use Cron\Infrastructure\Listeners\RenewSubscriptions;
use DateTime;
use Doctrine\DBAL\ParameterType;
use Psr\Http\Message\ResponseInterface;
use Shared\Domain\ValueObjects\CurrencyCode;
use Workspace\Domain\Entities\WorkspaceEntity;
use User\Domain\ValueObjects\Role;

/**
 * The seats, exactly as Claude Team (décision du 10/11): one seat per person,
 * Creator or Learner; more seats paid at once at the prorata and usable once
 * paid; fewer seats at the renewal, never below the seats taken; only the
 * owner buys.
 */
final class SeatsTest extends PaystackTestCase
{
    private Company $c;

    protected function setUp(): void
    {
        parent::setUp();
        // Owner, admin and creator take a Creator seat; the learner and the pending invitation a Learner seat.
        $this->c = $this->company('seats');
        $this->subscribeByCard(3, 2);
    }

    public function testTheSubscriptionHasTheSeatsItWasPaidFor(): void
    {
        $seats = $this->json($this->asOwner('GET', '/api/billing/overview'))['seats'];

        self::assertTrue($seats['by_seat']);
        self::assertSame([3, 3, 25000], [$seats['creator']['bought'], $seats['creator']['taken'], $seats['creator']['price']]);
        self::assertSame([2, 2, 2000], [$seats['learner']['bought'], $seats['learner']['taken'], $seats['learner']['price']]);
        self::assertSame(3 * 25000 + 2 * 2000, $seats['next_charge']);
    }

    public function testCheckoutNeverBuysFewerSeatsThanTheCompanyUses(): void
    {
        $plan = $this->plan();
        $response = $this->asOwner('POST', '/api/billing/checkout', ['id' => (string) $plan->getId(), 'gateway' => 'paystack', 'creator_seats' => 2]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('seats_invalid', $this->json($response)['code']);
    }

    public function testNoSeatLeftRefusesAnInvitationAndARoleChange(): void
    {
        $invite = $this->request('POST', "/api/workspaces/{$this->c->id()}/invitations", $this->c->owner, ['email' => 'plus@seats.test']);
        self::assertSame(422, $invite->getStatusCode(), (string) $invite->getBody());
        self::assertSame('seats_exhausted', $this->json($invite)['code']);

        $promote = $this->request('PATCH', "/api/workspaces/{$this->c->id()}/users/{$this->c->learner->getId()}", $this->c->owner, ['role' => 'creator']);
        self::assertSame(422, $promote->getStatusCode(), (string) $promote->getBody());
        self::assertSame('seats_exhausted', $this->json($promote)['code']);
        self::assertSame('learner', $this->connection()->fetchOne('SELECT role FROM workspace_membership WHERE user_id = ?', [$this->c->learner->getId()->getValue()->getBytes()], [ParameterType::BINARY]));
    }

    public function testASeatAddedIsChargedAtOnceOnTheCardAtTheProrataThenUsable(): void
    {
        $this->setPaidUntil('+15 days');

        $response = $this->asOwner('POST', '/api/billing/seats', ['creator_seats' => 4, 'learner_seats' => 2]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $charge = $this->requestsTo('/transaction/charge_authorization')[0]['body'];
        self::assertSame('AUTH_fake12345', $charge['authorization_code']);
        self::assertSame(12500 * 100, $charge['amount'], 'half of the period left: half the price of a seat');
        self::assertStringStartsWith('ord-', $charge['reference']);
        self::assertSame(4, $this->seats()['creator']['bought']);

        $promote = $this->request('PATCH', "/api/workspaces/{$this->c->id()}/users/{$this->c->learner->getId()}", $this->c->owner, ['role' => 'creator']);
        self::assertSame(200, $promote->getStatusCode(), (string) $promote->getBody());
    }

    public function testWithoutACardTheSeatsWaitForThePaymentPage(): void
    {
        $this->connection()->executeStatement('UPDATE subscription SET payment_authorization = NULL');

        $response = $this->asOwner('POST', '/api/billing/seats', ['creator_seats' => 3, 'learner_seats' => 3]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('https://checkout.paystack.com/fake', $this->json($response)['redirect']);
        self::assertSame(2, $this->seats()['learner']['bought'], 'not paid: not there');

        $reference = $this->requestsTo('/transaction/initialize')[0]['body']['reference'];
        $this->transaction($reference, 'success', $this->requestsTo('/transaction/initialize')[0]['body']['amount']);
        self::assertSame(200, $this->webhook($this->chargeSuccess($reference))->getStatusCode());

        self::assertSame(3, $this->seats()['learner']['bought']);
        self::assertSame(3, $this->seats()['creator']['bought'], 'the subscription stays');
    }

    public function testFewerSeatsWaitForTheRenewalNeverBelowTheSeatsTaken(): void
    {
        $this->asOwner('POST', '/api/billing/seats', ['creator_seats' => 4, 'learner_seats' => 2]);

        $below = $this->asOwner('POST', '/api/billing/seats', ['creator_seats' => 2, 'learner_seats' => 2]);
        self::assertSame(422, $below->getStatusCode());
        self::assertSame('seats_invalid', $this->json($below)['code']);

        $response = $this->asOwner('POST', '/api/billing/seats', ['creator_seats' => 3, 'learner_seats' => 2]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([4, 3], [$this->seats()['creator']['bought'], $this->seats()['creator']['next']], 'paid until the renewal');
        self::assertCount(1, $this->requestsTo('/transaction/charge_authorization'), 'nothing refunded, nothing charged');

        $this->setPaidUntil('+12 hours');
        $this->em()->clear();
        (new RenewSubscriptions($this->renewals))(new CronEvent());
        $this->em()->flush();

        $renewal = $this->requestsTo('/transaction/charge_authorization')[1]['body'];
        self::assertSame((3 * 25000 + 2 * 2000) * 100, $renewal['amount']);
        self::assertSame([3, 3], [$this->seats()['creator']['bought'], $this->seats()['creator']['next']]);
    }

    /** Nobody to pay: a free plan starts at once, Paystack set up or not. */
    public function testAFreePlanStartsWithoutAnyPayment(): void
    {
        $plan = new PlanEntity(new Title('Gratuit'), new Price(0), BillingCycle::MONTHLY);
        $this->em()->persist($plan);
        $this->em()->flush();

        $activate = fn(): ResponseInterface => $this->asOwner('POST', '/api/billing/checkout', ['id' => (string) $plan->getId(), 'creator_seats' => 3, 'learner_seats' => 2]);
        $response = $activate();

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('completed', $this->json($response)['status']);
        $subscription = $this->json($this->asOwner('GET', '/api/billing/overview'))['subscription'];
        self::assertTrue($subscription['is_entitled']);
        self::assertSame('Gratuit', $subscription['plan']['title']);
        self::assertSame([], $this->requestsTo('/transaction/initialize'));

        // Not a second time: it would give its credits again.
        $again = $activate();
        self::assertSame(422, $again->getStatusCode(), (string) $again->getBody());
        self::assertSame('free_plan_used', $this->json($again)['code']);
    }

    /** Décision du 02/01/2027: one person tries the free plan, and a creator more is a seat paid. */
    public function testThePlanLimitsItsCreators(): void
    {
        $plan = $this->plan();
        $admin = $this->user('plans@seats.test');
        $admin->setRole(Role::ADMIN);
        $this->em()->flush();
        $set = fn(?int $cap): ResponseInterface => $this->request('POST', "/admin/api/plans/{$plan->getId()}", $admin, ['creator_cap' => $cap]);
        $buy = fn(int $creators): ResponseInterface => $this->asOwner('POST', '/api/billing/seats', ['creator_seats' => $creators, 'learner_seats' => 2]);

        self::assertSame(400, $set(0)->getStatusCode(), 'the owner always has a seat');
        self::assertSame(3, $this->json($set(3))['creator_cap']);
        $this->connection()->executeStatement('UPDATE plan_snapshot SET creator_cap = 3');
        $this->em()->clear();

        self::assertSame('seats_invalid', $this->json($buy(4))['code']);
        $checkout = $this->asOwner('POST', '/api/billing/checkout', ['id' => (string) $plan->getId(), 'gateway' => 'paystack', 'creator_seats' => 4, 'learner_seats' => 2]);
        self::assertSame('seats_invalid', $this->json($checkout)['code']);

        $promote = fn(): ResponseInterface => $this->request('PATCH', "/api/workspaces/{$this->c->id()}/users/{$this->c->learner->getId()}", $this->c->owner, ['role' => 'creator']);
        self::assertSame('creator_cap_reached', $this->json($promote())['code']);

        // A period offered by the back office has no seats bought: the limit of the plan still holds.
        $this->connection()->executeStatement('UPDATE subscription SET creator_seats = NULL, learner_seats = NULL');
        $this->em()->clear();
        self::assertSame('creator_cap_reached', $this->json($promote())['code']);
    }

    public function testOnlyTheOwnerBuysSeats(): void
    {
        $response = $this->request('POST', '/api/billing/seats', $this->c->admin, ['creator_seats' => 5, 'learner_seats' => 2], ['X-Workspace-Id' => $this->c->id()]);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame([], $this->requestsTo('/transaction/charge_authorization'));
    }

    /** The seats paid by a card, as a verified first payment leaves them. */
    private function subscribeByCard(int $creators, int $learners): void
    {
        $plan = $this->plan();
        $workspace = $this->em()->find(WorkspaceEntity::class, $this->c->workspace->getId());
        $order = new OrderEntity($workspace, $plan, CurrencyCode::from('XOF'), creatorSeats: $creators, learnerSeats: $learners);
        $order->initiatePayment(new PaymentGateway(Paystack::LOOKUP_KEY));
        $this->em()->persist($order);
        $this->em()->flush();

        $reference = Paystack::orderReference($order);
        $this->transaction($reference, 'success', $order->getTotalPrice()->value * 100);
        self::assertSame(200, $this->webhook($this->chargeSuccess($reference))->getStatusCode());
    }

    private function plan(): PlanEntity
    {
        $plan = new PlanEntity(new Title('Equipe'), new Price(25000), BillingCycle::MONTHLY);
        $plan->setLearnerSeatPrice(2000);
        $this->em()->persist($plan);
        $this->em()->persist($plan->getSnapshot());
        $this->em()->flush();

        return $plan;
    }

    /** @param array<string,mixed> $body */
    private function asOwner(string $method, string $path, array $body = []): ResponseInterface
    {
        return $this->request($method, $path, $this->c->owner, $body, ['X-Workspace-Id' => $this->c->id()]);
    }

    /** @return array<string,mixed> */
    private function seats(): array
    {
        $this->em()->clear();

        return $this->json($this->asOwner('GET', '/api/billing/overview'))['seats'];
    }

    private function setPaidUntil(string $when): void
    {
        $this->connection()->executeStatement(
            'UPDATE subscription s JOIN workspace w ON w.subscription_id = s.id SET s.paid_until = ?, s.renew_at = ? WHERE w.id = ?',
            [(new DateTime($when))->format('Y-m-d H:i:s'), (new DateTime($when))->format('Y-m-d H:i:s'), $this->c->workspace->getId()->getValue()->getBytes()],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY],
        );
        $this->em()->clear();
    }
}
