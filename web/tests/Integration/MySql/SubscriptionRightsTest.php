<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Application\Services\QuotaService;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\ExternalId;
use Billing\Domain\ValueObjects\PaymentGateway;
use Billing\Domain\ValueObjects\Quota;
use Billing\Domain\ValueObjects\SubscriptionStatus;
use Billing\Infrastructure\Payments\Paystack\Paystack;
use Cron\Domain\Events\CronEvent;
use Cron\Infrastructure\Listeners\RemindExpiringSubscriptions;
use Cron\Infrastructure\Listeners\RenewSubscriptions;
use DateTime;
use Doctrine\DBAL\ParameterType;
use Shared\Infrastructure\Crypto\EncrypterInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Support\RecordingTransport;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Email;

/** Criterion 12: the rights end with the paid period. No test here runs a cron unless it says so. */
final class SubscriptionRightsTest extends PaystackTestCase
{
    private Company $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->company('rights');
    }

    public function testRightsEndAtTheDueDateWithoutAnyScheduledTask(): void
    {
        $this->setPaidUntil('+1 minute');
        self::assertTrue($this->quotas()->consume($this->workspace(), Quota::STORAGE_BYTES, 60));
        self::assertSame(200, $this->invite('avant@rights.test')->getStatusCode());

        $this->setPaidUntil('-1 second');

        self::assertFalse($this->quotas()->consume($this->workspace(), Quota::STORAGE_BYTES, 60));
        self::assertSame(SubscriptionStatus::PAST_DUE, $this->workspace()->getSubscription()->getStatus());
        self::assertSame(422, $this->invite('apres@rights.test')->getStatusCode());
        self::assertNull($this->workspace()->getEntitledSubscription());
    }

    public function testAnAcceptedInvitationNeedsARightToo(): void
    {
        $guest = $this->guest();
        $this->setPaidUntil('-1 second');

        $response = $this->request('POST', '/api/workspaces/invitations/accept', $guest, ['token' => $this->c->invitationToken]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertFalse($this->workspace()->hasUser($guest));
    }

    public function testASubscriptionNeverPaidGivesNothing(): void
    {
        $workspace = $this->workspace();
        $subscription = new SubscriptionEntity($workspace, $workspace->getSubscription()->getPlan());
        $workspace->subscribe($subscription);
        $this->em()->persist($subscription);
        $this->em()->flush();

        self::assertFalse($this->workspace()->getSubscription()->isEntitled());
    }

    public function testNoSubscriptionMeansNoNewMember(): void
    {
        $workspace = $this->workspace();
        $workspace->removeSubscription();
        $this->em()->flush();

        self::assertSame(422, $this->invite('sans@rights.test')->getStatusCode());
        self::assertFalse($this->quotas()->consume($this->workspace(), Quota::MEMBERS, 1));
    }

    public function testACardIsRenewedByItsAuthorizationAndTheRightsContinue(): void
    {
        $this->payByCard();
        $this->setPaidUntil('+12 hours');
        $before = $this->workspace()->getSubscription()->getPaidUntil()->getTimestamp();

        $this->cron();

        $charge = $this->requestsTo('/transaction/charge_authorization')[0]['body'];
        self::assertSame('AUTH_fake12345', $charge['authorization_code']);
        self::assertSame('paid-with@agent-formation.test', $charge['email']);
        self::assertSame(2500000, $charge['amount']);
        self::assertSame('XOF', $charge['currency']);

        $subscription = $this->workspace()->getSubscription();
        self::assertSame($before + 30 * 86400, $subscription->getPaidUntil()->getTimestamp());
        self::assertNull($subscription->getRenewalReference());
        self::assertSame('completed', $this->connection()->fetchOne(
            'SELECT status FROM `order` WHERE external_id = ?',
            [$charge['reference']],
        ));
    }

    public function testACardNotDueIsNotCharged(): void
    {
        $this->payByCard();

        $this->cron();

        self::assertSame([], $this->requestsTo('/transaction/charge_authorization'));
    }

    public function testACronRunTwiceChargesOnce(): void
    {
        $this->payByCard();
        $this->setPaidUntil('+12 hours');

        $this->cron();
        $this->cron();

        self::assertCount(1, $this->requestsTo('/transaction/charge_authorization'));
    }

    public function testAnUnpaidRenewalKeepsThePaidDaysThenCuts(): void
    {
        $this->payByCard();
        $this->setPaidUntil('+12 hours');
        $this->setWorld(['next_charge' => 'failed']);

        $this->cron();

        $subscription = $this->workspace()->getSubscription();
        self::assertTrue($subscription->isUnpaid());
        self::assertNull($subscription->getRenewalReference());
        self::assertTrue($subscription->isEntitled(), 'The day already paid stays paid.');
        self::assertSame(0, $this->renewalOrders());

        // The end of the paid period, with no cron since.
        $this->setPaidUntil('-1 second');
        self::assertFalse($this->workspace()->getSubscription()->isEntitled());
        self::assertFalse($this->quotas()->consume($this->workspace(), Quota::STORAGE_BYTES, 1));
    }

    public function testAFailedRenewalIsRetriedDailyThenLeftToTheOwner(): void
    {
        $this->payByCard();
        $this->setPaidUntil('+12 hours');
        $this->setWorld(['next_charge' => 'failed']);

        $this->cron();
        $this->cron();
        self::assertCount(1, $this->requestsTo('/transaction/charge_authorization'), 'Not before a day.');

        foreach ([2, 3, 4] as $attempt) {
            $this->connection()->executeStatement("UPDATE subscription SET renewal_attempted_at = NOW() - INTERVAL 2 DAY");
            $this->cron();
        }

        $references = array_column(array_column($this->requestsTo('/transaction/charge_authorization'), 'body'), 'reference');
        self::assertCount(3, $references, 'Three attempts at most.');
        self::assertCount(3, array_unique($references), 'Each with its own reference.');
    }

    public function testAChargeWhoseAnswerIsLostIsReadBackAndNeverChargedTwice(): void
    {
        $this->payByCard();
        $this->setPaidUntil('+12 hours');
        $before = $this->workspace()->getSubscription()->getPaidUntil()->getTimestamp();

        // Paystack took the money and the answer never came.
        $this->setWorld(['lose_charge_answer' => true]);
        $this->cron();
        $this->setWorld(['lose_charge_answer' => false]);
        self::assertNotNull($this->workspace()->getSubscription()->getRenewalReference());

        $this->cron();

        self::assertCount(1, $this->requestsTo('/transaction/charge_authorization'));
        self::assertSame($before + 30 * 86400, $this->workspace()->getSubscription()->getPaidUntil()->getTimestamp());
    }

    public function testARenewalStillInProgressGivesNothingYet(): void
    {
        $this->payByCard();
        $this->setPaidUntil('+12 hours');
        $before = $this->workspace()->getSubscription()->getPaidUntil()->getTimestamp();
        $this->setWorld(['next_charge' => 'pending']);

        $this->cron();

        $subscription = $this->workspace()->getSubscription();
        self::assertSame($before, $subscription->getPaidUntil()->getTimestamp());
        self::assertNotNull($subscription->getRenewalReference());
    }

    public function testTheWebhookAndTheCronOfARenewalApplyItOnce(): void
    {
        $this->payByCard();
        $this->setPaidUntil('+12 hours');
        $before = $this->workspace()->getSubscription()->getPaidUntil()->getTimestamp();
        $this->setWorld(['next_charge' => 'pending']);
        $this->cron();
        $reference = $this->workspace()->getSubscription()->getRenewalReference();
        $this->transaction($reference, 'success', 2500000);

        self::assertSame(200, $this->webhook($this->chargeSuccess($reference))->getStatusCode());
        self::assertSame(200, $this->webhook($this->chargeSuccess($reference) . ' ')->getStatusCode(), 'A repeat with another body.');
        $this->cron();

        self::assertSame($before + 30 * 86400, $this->workspace()->getSubscription()->getPaidUntil()->getTimestamp());
        self::assertSame(1, $this->renewalOrders());
    }

    public function testARenewalPaidWithTheWrongAmountGivesNothing(): void
    {
        $this->payByCard();
        $this->setPaidUntil('+12 hours');
        $before = $this->workspace()->getSubscription()->getPaidUntil()->getTimestamp();
        $this->setWorld(['next_charge' => 'pending']);
        $this->cron();
        $reference = $this->workspace()->getSubscription()->getRenewalReference();
        $this->transaction($reference, 'success', 100);

        $this->cron();

        $subscription = $this->workspace()->getSubscription();
        self::assertSame($before, $subscription->getPaidUntil()->getTimestamp());
        self::assertTrue($subscription->isUnpaid());
    }

    public function testResiliationStopsTheChargesAndKeepsThePaidDays(): void
    {
        $this->payByCard();

        $response = $this->request('DELETE', '/api/billing/subscription', $this->c->owner, headers: ['X-Workspace-Id' => $this->c->id()]);
        self::assertSame(204, $response->getStatusCode());

        $subscription = $this->workspace()->getSubscription();
        self::assertNull($subscription->getPaymentAuthorization(), 'Nothing left to charge with.');
        self::assertTrue($subscription->isEntitled());
        self::assertEquals($subscription->getPaidUntil(), $subscription->getCancelAt());

        $this->setPaidUntil('+12 hours');
        $this->cron();
        self::assertSame([], $this->requestsTo('/transaction/charge_authorization'));
    }

    public function testMobileMoneyIsNeverChargedAndIsRemindedOnceBeforeTheDueDate(): void
    {
        $this->setPaidUntil('+3 days');
        $this->connection()->executeStatement('UPDATE subscription SET payment_authorization = NULL');
        $transport = $this->service(TransportInterface::class);
        \assert($transport instanceof RecordingTransport);
        $sent = count($transport->sent);

        $this->cron();
        $this->cron();

        self::assertSame([], $this->requestsTo('/transaction/charge_authorization'));
        self::assertCount($sent + 1, $transport->sent, 'One reminder per period.');
        self::assertSame(['owner@rights.test'], array_map(
            static fn($address): string => $address->getAddress(),
            $transport->sent[$sent]->getEnvelope()->getRecipients(),
        ));
    }

    public function testAPrepaidPeriodFarFromItsEndIsNotReminded(): void
    {
        $transport = $this->service(TransportInterface::class);
        $sent = count($transport->sent);

        $this->cron();

        self::assertCount($sent, $transport->sent);
    }

    public function testAYearlyPlanIsPaidForAYearAndItsCreditsResetEachWindow(): void
    {
        $workspace = $this->workspace();
        $plan = new \Billing\Domain\Entities\PlanEntity(
            new \Billing\Domain\ValueObjects\Title('Annuel'),
            new \Billing\Domain\ValueObjects\Price(100),
            \Billing\Domain\ValueObjects\BillingCycle::YEARLY,
        );
        $plan->setCredits(10, 0);
        $snapshot = $plan->getSnapshot();
        $this->em()->persist($plan);
        $this->em()->persist($snapshot);
        $subscription = new SubscriptionEntity($workspace, $snapshot);
        $subscription->grantPeriod();
        $workspace->subscribe($subscription);
        $this->em()->persist($subscription);
        $this->em()->flush();

        self::assertEqualsWithDelta(time() + 365 * 86400, $subscription->getPaidUntil()->getTimestamp(), 5);
        $credits = $this->service(\Billing\Application\Services\Credits::class);
        $credits->consume($this->workspace(), null, 'chat', 10);
        self::assertSame(0.0, $credits->balance($this->workspace())['available']);

        // Forty days later: the next window, no cron in between.
        $this->connection()->executeStatement(
            'UPDATE subscription SET created_at = NOW() - INTERVAL 40 DAY WHERE id = ?',
            [$subscription->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        $this->em()->clear();
        self::assertSame(10.0, $credits->balance($this->workspace())['available'], 'the plan credits are back');
    }

    private function cron(): void
    {
        $this->em()->clear();
        (new RenewSubscriptions($this->renewals))(new CronEvent());
        $this->service(RemindExpiringSubscriptions::class)(new CronEvent());
        $this->em()->flush();
        $this->em()->clear();
    }

    /** The subscription paid by a card, as a verified first payment leaves it. */
    private function payByCard(): void
    {
        $order = $this->pendingOrder($this->c);
        $reference = Paystack::orderReference($order);
        $this->transaction($reference, 'success', 2500000);
        self::assertSame(200, $this->webhook($this->chargeSuccess($reference))->getStatusCode());
    }

    private function setPaidUntil(string $when): void
    {
        $this->connection()->executeStatement(
            'UPDATE subscription s JOIN workspace w ON w.subscription_id = s.id SET s.paid_until = ?, s.renew_at = ? WHERE w.id = ?',
            [
                (new DateTime($when))->format('Y-m-d H:i:s'),
                (new DateTime($when))->format('Y-m-d H:i:s'),
                $this->c->workspace->getId()->getValue()->getBytes(),
            ],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY],
        );
        $this->em()->clear();
    }

    private function invite(string $email): \Psr\Http\Message\ResponseInterface
    {
        return $this->request('POST', "/api/workspaces/{$this->c->id()}/invitations", $this->c->owner, ['email' => $email]);
    }

    private function guest(): UserEntity
    {
        $guest = $this->user('guest@rights.test');
        $this->em()->flush();

        return $guest;
    }

    private function workspace(): WorkspaceEntity
    {
        $this->em()->clear();

        return $this->em()->find(WorkspaceEntity::class, $this->c->workspace->getId());
    }

    private function quotas(): QuotaService
    {
        return $this->service(QuotaService::class);
    }

    private function renewalOrders(): int
    {
        return (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM `order` WHERE external_id LIKE 'ren-%'");
    }
}
