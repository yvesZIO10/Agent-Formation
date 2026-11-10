<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\OrderStatus;
use Billing\Infrastructure\Payments\Paystack\Paystack;
use Doctrine\DBAL\ParameterType;
use Workspace\Domain\Entities\WorkspaceEntity;

/** First payments and webhooks, through the real routes, against the fake Paystack. */
final class PaystackPaymentTest extends PaystackTestCase
{
    private Company $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->company('pay');
    }

    public function testCheckoutStartsATransactionInSubunitsOfXof(): void
    {
        $plans = $this->connection()->fetchAllAssociative("SELECT HEX(id) id FROM plan WHERE title LIKE 'PROVISOIRE%' ORDER BY price");
        self::assertCount(3, $plans);
        $id = strtolower(preg_replace('/(.{8})(.{4})(.{4})(.{4})(.{12})/', '$1-$2-$3-$4-$5', $plans[0]['id']));

        $response = $this->request(
            'POST',
            '/api/billing/checkout',
            $this->c->owner,
            ['id' => $id, 'gateway' => 'paystack'],
            ['X-Workspace-Id' => $this->c->id()],
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('https://checkout.paystack.com/fake', $this->json($response)['redirect']);

        $sent = $this->requestsTo('/transaction/initialize')[0];
        // As Claude Team, the seats the company uses: owner, admin and creator take a Creator seat (25 000),
        // the learner and the pending invitation a Learner seat (2 000). XOF is multiplied by 100.
        self::assertSame((3 * 25000 + 2 * 2000) * 100, $sent['body']['amount']);
        self::assertSame('XOF', $sent['body']['currency']);
        self::assertSame('Bearer ' . self::SECRET, $sent['authorization']);
        self::assertStringStartsWith('ord-', $sent['body']['reference']);
    }

    /** @dataProvider onlyTheOwnerPays */
    public function testOnlyTheOwnerPays(string $role): void
    {
        foreach (['POST /api/billing/checkout', 'DELETE /api/billing/subscription'] as $route) {
            [$method, $path] = explode(' ', $route);
            $response = $this->request(
                $method,
                $path,
                $this->c->$role,
                ['id' => (string) $this->c->order->getPlan()->getPlan()->getId(), 'gateway' => 'paystack'],
                ['X-Workspace-Id' => $this->c->id()],
            );

            self::assertSame(403, $response->getStatusCode(), $route);
        }

        self::assertSame([], $this->requestsTo('/transaction'));
    }

    /** @return iterable<string,array{string}> */
    public static function onlyTheOwnerPays(): iterable
    {
        yield 'admin' => ['admin'];
        yield 'creator' => ['creator'];
        yield 'learner' => ['learner'];
    }

    public function testACallbackIsAppliedOnlyIfTheApiVerifiesThePayment(): void
    {
        $order = $this->pendingOrder($this->c);
        $reference = Paystack::orderReference($order);
        $this->transaction($reference, 'success', 2500000);

        $response = $this->returnFromPaystack($order, ['reference' => $reference, 'trxref' => $reference]);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(OrderStatus::COMPLETED, $this->order($order)->getStatus());

        $subscription = $this->workspace()->getSubscription();
        self::assertSame($reference, $subscription->getExternalId()->value);
        self::assertTrue($subscription->isEntitled());
        self::assertEqualsWithDelta(time() + 30 * 86400, $subscription->getPaidUntil()->getTimestamp(), 5);
        self::assertSame('paid-with@agent-formation.test', $subscription->getPaymentAuthorizationEmail());
        self::assertStringNotContainsString('AUTH_', (string) $subscription->getPaymentAuthorization(), 'Encrypted at rest.');
        self::assertNotNull($subscription->getPaymentAuthorization());
    }

    /**
     * Whatever the URL says, and whatever a callback claims.
     *
     * @dataProvider unpaidTransactions
     * @param array{0:string,1:int,2?:array<string,mixed>}|null $transaction
     */
    public function testAPaymentThatIsNotVerifiedHasNoEffect(?array $transaction): void
    {
        $before = $this->workspace()->getSubscription()->getId();
        $order = $this->pendingOrder($this->c);
        $reference = Paystack::orderReference($order);
        if ($transaction !== null) {
            $this->transaction($reference, ...$transaction);
        }

        $this->returnFromPaystack($order, ['reference' => $reference, 'trxref' => $reference, 'status' => 'success']);
        $this->webhook($this->chargeSuccess($reference));

        self::assertSame(OrderStatus::PENDING, $this->order($order)->getStatus());
        self::assertTrue($before->equals($this->workspace()->getSubscription()->getId()));
    }

    /** @return iterable<string,array{0:?array<int,mixed>}> */
    public static function unpaidTransactions(): iterable
    {
        yield 'unknown to Paystack' => [null];
        yield 'abandoned' => [['abandoned', 2500000]];
        yield 'failed' => [['failed', 2500000]];
        yield 'ongoing' => [['ongoing', 2500000]];
        yield 'reversed' => [['reversed', 2500000]];
        yield 'paid less' => [['success', 100]];
        yield 'paid in XOF without the subunits' => [['success', 25000]];
        yield 'another currency' => [['success', 2500000, ['currency' => 'NGN']]];
    }

    public function testAReferenceInTheUrlPointingAtAPaidTransactionProvesNothing(): void
    {
        $order = $this->pendingOrder($this->c);
        $this->transaction('ord-another-paid-order', 'success', 2500000);

        $this->returnFromPaystack($order, ['reference' => 'ord-another-paid-order', 'trxref' => 'ord-another-paid-order']);

        self::assertSame(OrderStatus::PENDING, $this->order($order)->getStatus());
    }

    public function testAMobileMoneyPaymentGivesAPrepaidPeriod(): void
    {
        $order = $this->pendingOrder($this->c);
        $reference = Paystack::orderReference($order);
        $this->transaction($reference, 'success', 2500000, [
            'channel' => 'mobile_money',
            'authorization' => ['authorization_code' => 'AUTH_momo', 'channel' => 'mobile_money', 'reusable' => false],
        ]);

        self::assertSame(200, $this->webhook($this->chargeSuccess($reference))->getStatusCode());

        $subscription = $this->workspace()->getSubscription();
        self::assertTrue($subscription->isEntitled());
        self::assertNull($subscription->getPaymentAuthorization());
    }

    public function testACardThatIsNotReusableIsPrepaidToo(): void
    {
        $order = $this->pendingOrder($this->c);
        $reference = Paystack::orderReference($order);
        $this->transaction($reference, 'success', 2500000, [
            'authorization' => ['authorization_code' => 'AUTH_once', 'channel' => 'card', 'reusable' => false],
        ]);

        $this->webhook($this->chargeSuccess($reference));

        self::assertNull($this->workspace()->getSubscription()->getPaymentAuthorization());
    }

    /** @dataProvider forgedSignatures */
    public function testAWebhookWithAFalseSignatureIsRejected(string $signature): void
    {
        $order = $this->pendingOrder($this->c);
        $reference = Paystack::orderReference($order);
        $this->transaction($reference, 'success', 2500000);

        $response = $this->webhook($this->chargeSuccess($reference), $signature);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(OrderStatus::PENDING, $this->order($order)->getStatus());
        self::assertSame([], $this->requestsTo('/transaction/verify'), 'Nothing is read before the signature holds.');
        self::assertSame(0, $this->webhookEvents());
    }

    /** @return iterable<string,array{string}> */
    public static function forgedSignatures(): iterable
    {
        yield 'missing' => [''];
        yield 'garbage' => ['not-a-signature'];
        yield 'signed with another key' => [hash_hmac('sha512', 'x', 'sk_test_someone_else')];
        yield 'sha256 of the right key' => [hash_hmac('sha256', '{"event":"charge.success"}', self::SECRET)];
    }

    public function testAWebhookForAnUnknownGatewayIsNotFound(): void
    {
        self::assertSame(404, $this->webhook('{}', gateway: 'inconnu')->getStatusCode());
    }

    public function testASignatureOfAnotherBodyIsRejected(): void
    {
        $order = $this->pendingOrder($this->c);
        $this->transaction(Paystack::orderReference($order), 'success', 2500000);

        $response = $this->webhook(
            $this->chargeSuccess(Paystack::orderReference($order)),
            hash_hmac('sha512', $this->chargeSuccess('ord-something-else'), self::SECRET),
        );

        self::assertSame(400, $response->getStatusCode());
    }

    public function testAWebhookReplayedHasNoSecondEffect(): void
    {
        $order = $this->pendingOrder($this->c);
        $reference = Paystack::orderReference($order);
        $this->transaction($reference, 'success', 2500000);
        $body = $this->chargeSuccess($reference);

        foreach ([1, 2, 3] as $delivery) {
            self::assertSame(200, $this->webhook($body)->getStatusCode(), "delivery $delivery");
        }

        $subscription = $this->workspace()->getSubscription();
        self::assertEqualsWithDelta(time() + 30 * 86400, $subscription->getPaidUntil()->getTimestamp(), 5);
        self::assertCount(1, $this->requestsTo('/transaction/verify'), 'The repeats stop at the event record.');
        self::assertSame(1, $this->webhookEvents());
        self::assertSame(1, $this->subscriptionsOf($order));
    }

    public function testTheCallbackAndTheWebhookInAnyOrderApplyThePaymentOnce(): void
    {
        $first = $this->pendingOrder($this->c);
        $this->transaction(Paystack::orderReference($first), 'success', 2500000);
        $this->webhook($this->chargeSuccess(Paystack::orderReference($first)));
        $this->returnFromPaystack($first, []);

        self::assertSame(1, $this->subscriptionsOf($first));

        $other = $this->company('other');
        $second = $this->pendingOrder($other);
        $this->transaction(Paystack::orderReference($second), 'success', 2500000);
        $this->returnFromPaystack($second, []);
        $this->webhook($this->chargeSuccess(Paystack::orderReference($second)));

        self::assertSame(1, $this->subscriptionsOf($second));
    }

    public function testAWebhookThatFailsIsAppliedByItsRetry(): void
    {
        $order = $this->pendingOrder($this->c);
        $reference = Paystack::orderReference($order);
        $this->transaction($reference, 'success', 2500000);
        $body = $this->chargeSuccess($reference);

        $this->setWorld(['down' => true]);
        self::assertSame(400, $this->webhook($body)->getStatusCode(), 'No 200: Paystack will retry.');
        self::assertSame(OrderStatus::PENDING, $this->order($order)->getStatus());

        $this->setWorld(['down' => false]);
        self::assertSame(200, $this->webhook($body)->getStatusCode());
        self::assertSame(OrderStatus::COMPLETED, $this->order($order)->getStatus());
    }

    public function testAnEventOfSomethingElseIsAcknowledged(): void
    {
        self::assertSame(200, $this->webhook('{"event":"transfer.success","data":{"reference":"x"}}')->getStatusCode());
        self::assertSame(200, $this->webhook($this->chargeSuccess('ord-00000000-0000-4000-8000-000000000000'))->getStatusCode());
        self::assertSame(200, $this->webhook($this->chargeSuccess('someone-elses-reference'))->getStatusCode());
    }

    public function testPayingTheSamePlanEarlyKeepsTheDaysLeft(): void
    {
        $order = $this->pendingOrder($this->c);
        $reference = Paystack::orderReference($order);
        $this->transaction($reference, 'success', 2500000, ['channel' => 'mobile_money']);
        $this->webhook($this->chargeSuccess($reference));
        $paidUntil = $this->workspace()->getSubscription()->getPaidUntil()->getTimestamp();

        $workspace = $this->workspace();
        $paid = $this->em()->find(OrderEntity::class, $order->getId());
        $next = new OrderEntity($workspace, $paid->getPlan()->getPlan(), $paid->getCurrencyCode());
        $next->initiatePayment(new \Billing\Domain\ValueObjects\PaymentGateway(Paystack::LOOKUP_KEY));
        $this->em()->persist($next);
        $this->em()->flush();
        $this->transaction(Paystack::orderReference($next), 'success', 2500000, ['channel' => 'mobile_money']);
        $this->webhook($this->chargeSuccess(Paystack::orderReference($next)));

        $subscription = $this->workspace()->getSubscription();
        self::assertSame(Paystack::orderReference($next), $subscription->getExternalId()->value);
        self::assertSame($paidUntil + 30 * 86400, $subscription->getPaidUntil()->getTimestamp());
    }

    /** @param array<string,string> $query */
    private function returnFromPaystack(OrderEntity $order, array $query): \Psr\Http\Message\ResponseInterface
    {
        return $this->request('GET', "/payment-callback/{$order->getId()}/paystack?" . http_build_query($query), null);
    }

    private function order(OrderEntity $order): OrderEntity
    {
        $this->em()->clear();

        return $this->em()->find(OrderEntity::class, $order->getId());
    }

    private function workspace(): WorkspaceEntity
    {
        $this->em()->clear();

        return $this->em()->find(WorkspaceEntity::class, $this->c->workspace->getId());
    }

    private function subscriptionsOf(OrderEntity $order): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM subscription WHERE order_id = ?',
            [$order->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
    }

    private function webhookEvents(): int
    {
        return (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM payment_webhook_event WHERE gateway = 'paystack'");
    }
}
