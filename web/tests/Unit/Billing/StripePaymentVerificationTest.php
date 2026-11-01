<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Billing\Infrastructure\Currency\ExchangeInterface;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Gateways\Stripe\Client;
use Billing\Infrastructure\Payments\Gateways\Stripe\Stripe;
use Billing\Infrastructure\Payments\Helper;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\CurrencyCode;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiConnectionException;
use Stripe\PaymentIntent;
use Stripe\SetupIntent;
use Tests\Support\Fixtures;

/**
 * US-103: an order is only completed by a Stripe payment that succeeded, that
 * belongs to this order and that carries its amount. The Stripe API is
 * simulated: no request leaves the test.
 */
final class StripePaymentVerificationTest extends TestCase
{
    private const AMOUNT = 1000;

    /** @var list<array{string, mixed}> Calls received by the simulated API. */
    private array $calls = [];

    public function testSucceededPaymentOfTheExactAmountCompletesTheOrder(): void
    {
        $order = $this->order(BillingCycle::ONE_TIME);

        $charge = $this->gateway(['paymentIntents' => $this->intent($order)])
            ->completePurchase($order, ['payment_intent' => 'pi_test']);

        self::assertSame('ch_test', $charge);
        self::assertSame('pi_test', $this->calls[0][1]);
    }

    /**
     * @dataProvider refusedPayments
     * @param array<string, mixed> $changes
     */
    public function testPaymentThatDoesNotMatchTheOrderIsRefused(array $changes, string $reason): void
    {
        $order = $this->order(BillingCycle::ONE_TIME);

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage($reason);

        $this->gateway(['paymentIntents' => $this->intent($order, $changes)])
            ->completePurchase($order, ['payment_intent' => 'pi_test']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refusedPayments(): iterable
    {
        $other = ['order_id' => '00000000-0000-4000-8000-000000000000'];

        yield 'not paid yet' => [['status' => 'requires_payment_method'], 'Payment intent not succeeded'];
        yield 'processing' => [['status' => 'processing'], 'Payment intent not succeeded'];
        yield 'canceled' => [['status' => 'canceled'], 'Payment intent not succeeded'];
        yield 'paid for another order' => [['metadata' => $other], 'Payment intent does not match order'];
        yield 'no order reference' => [['metadata' => []], 'Payment intent does not match order'];
        yield 'one cent less' => [['amount' => self::AMOUNT - 1], 'Payment amount or currency does not match order'];
        yield 'a tenth of the price' => [['amount' => 100], 'Payment amount or currency does not match order'];
        yield 'more than the price' => [['amount' => self::AMOUNT + 1], 'Payment amount or currency does not match order'];
        yield 'same figure, weaker currency' => [['currency' => 'xof'], 'Payment amount or currency does not match order'];
    }

    public function testCurrencyIsComparedWhateverItsCase(): void
    {
        $order = $this->order(BillingCycle::ONE_TIME);

        $charge = $this->gateway(['paymentIntents' => $this->intent($order, ['currency' => 'USD'])])
            ->completePurchase($order, ['payment_intent' => 'pi_test']);

        self::assertSame('ch_test', $charge);
    }

    public function testCallbackWithoutPaymentReferenceAsksNothingToTheProvider(): void
    {
        $order = $this->order(BillingCycle::ONE_TIME);

        try {
            $this->gateway([])->completePurchase($order, []);
            self::fail('An order was completed without a payment reference.');
        } catch (PaymentException $exception) {
            self::assertSame('Missing parameter: payment_intent', $exception->getMessage());
        }

        self::assertSame([], $this->calls);
    }

    public function testProviderFailureNeverCompletesTheOrder(): void
    {
        $order = $this->order(BillingCycle::ONE_TIME);
        $failing = new class {
            public function retrieve(): never
            {
                throw new ApiConnectionException('Could not connect to Stripe');
            }
        };

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage('Could not connect to Stripe');

        $this->gateway(['paymentIntents' => $failing])->completePurchase($order, ['payment_intent' => 'pi_test']);
    }

    public function testActiveSubscriptionOfTheOrderCompletesARecurringOrder(): void
    {
        $order = $this->order(BillingCycle::MONTHLY);
        $intent = PaymentIntent::constructFrom([
            'id' => 'pi_test',
            'status' => 'succeeded',
            'latest_charge' => ['invoice' => ['subscription' => $this->subscription($order, 'active')]],
        ]);

        $subscription = $this->gateway(['paymentIntents' => $this->service($intent)])
            ->completePurchase($order, ['payment_intent' => 'pi_test']);

        self::assertSame('sub_test', $subscription);
    }

    /** @dataProvider refusedSubscriptions */
    public function testSubscriptionThatDoesNotMatchTheOrderIsRefused(
        string $intentStatus,
        string $subscriptionStatus,
        bool $sameOrder,
        string $reason,
    ): void {
        $order = $this->order(BillingCycle::MONTHLY);
        $subscription = $this->subscription($sameOrder ? $order : $this->order(BillingCycle::MONTHLY), $subscriptionStatus);
        $intent = PaymentIntent::constructFrom([
            'id' => 'pi_test',
            'status' => $intentStatus,
            'latest_charge' => ['invoice' => ['subscription' => $subscription]],
        ]);

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage($reason);

        $this->gateway(['paymentIntents' => $this->service($intent)])
            ->completePurchase($order, ['payment_intent' => 'pi_test']);
    }

    /** @return iterable<string, array{string, string, bool, string}> */
    public static function refusedSubscriptions(): iterable
    {
        yield 'first payment not succeeded' => ['requires_action', 'incomplete', true, 'Payment intent not succeeded'];
        yield 'subscription of another order' => ['succeeded', 'active', false, 'Subscription does not match order'];
        yield 'subscription not active' => ['succeeded', 'incomplete', true, 'Subscription not active'];
        yield 'subscription canceled' => ['succeeded', 'canceled', true, 'Subscription not active'];
        yield 'subscription unpaid' => ['succeeded', 'unpaid', true, 'Subscription not active'];
    }

    public function testTrialSubscriptionIsFoundAmongTheSubscriptionsOfTheCustomer(): void
    {
        $order = $this->order(BillingCycle::MONTHLY);
        $other = $this->subscription($this->order(BillingCycle::MONTHLY), 'active', 'sub_other');
        $mine = $this->subscription($order, 'trialing');
        $subscriptions = new class ([$other, $mine]) {
            /** @param list<array<string, mixed>> $items */
            public function __construct(private array $items)
            {
            }

            /** @return list<\Stripe\Subscription> */
            public function all(): array
            {
                return array_map(static fn (array $item) => \Stripe\Subscription::constructFrom($item), $this->items);
            }
        };
        $setup = SetupIntent::constructFrom(['id' => 'seti_test', 'status' => 'succeeded', 'customer' => ['id' => 'cus_test']]);
        $setup->customer->subscriptions = $subscriptions;

        $subscription = $this->gateway(['setupIntents' => $this->service($setup)])
            ->completePurchase($order, ['setup_intent' => 'seti_test']);

        self::assertSame('sub_test', $subscription);
    }

    public function testCompletedCheckoutSessionOfTheOrderIsAccepted(): void
    {
        $order = $this->order(BillingCycle::ONE_TIME);
        $session = $this->session('complete', 'payment', $this->intentData($order));

        $charge = $this->gateway(['checkout' => (object) ['sessions' => $this->service($session)]])
            ->completePurchase($order, ['session_id' => 'cs_test']);

        self::assertSame('ch_test', $charge);
    }

    /** @dataProvider refusedCheckoutSessions */
    public function testCheckoutSessionThatDoesNotMatchTheOrderIsRefused(
        string $status,
        string $intentStatus,
        bool $sameOrder,
        string $reason,
    ): void {
        $order = $this->order(BillingCycle::ONE_TIME);
        $paidOrder = $sameOrder ? $order : $this->order(BillingCycle::ONE_TIME);
        $session = $this->session($status, 'payment', $this->intentData($paidOrder, ['status' => $intentStatus]));

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage($reason);

        $this->gateway(['checkout' => (object) ['sessions' => $this->service($session)]])
            ->completePurchase($order, ['session_id' => 'cs_test']);
    }

    /** @return iterable<string, array{string, string, bool, string}> */
    public static function refusedCheckoutSessions(): iterable
    {
        yield 'session still open' => ['open', 'succeeded', true, 'Checkout session not complete'];
        yield 'session expired' => ['expired', 'succeeded', true, 'Checkout session not complete'];
        yield 'payment not succeeded' => ['complete', 'processing', true, 'Payment intent not succeeded'];
        yield 'session of another order' => ['complete', 'succeeded', false, 'Payment intent does not match order'];
    }

    public function testCheckoutSubscriptionMustBeActiveAndBelongToTheOrder(): void
    {
        $order = $this->order(BillingCycle::MONTHLY);
        $accepted = $this->session('complete', 'subscription', null, $this->subscription($order, 'active'));
        $foreign = $this->session(
            'complete',
            'subscription',
            null,
            $this->subscription($this->order(BillingCycle::MONTHLY), 'active'),
        );
        $inactive = $this->session('complete', 'subscription', null, $this->subscription($order, 'past_due'));

        self::assertSame(
            'sub_test',
            $this->gateway(['checkout' => (object) ['sessions' => $this->service($accepted)]])
                ->completePurchase($order, ['session_id' => 'cs_test']),
        );

        foreach ([$foreign, $inactive] as $session) {
            try {
                $this->gateway(['checkout' => (object) ['sessions' => $this->service($session)]])
                    ->completePurchase($order, ['session_id' => 'cs_test']);
                self::fail('A checkout subscription that does not match the order was accepted.');
            } catch (PaymentException) {
                // Expected.
            }
        }
    }

    public function testOneTimePaymentIsCreatedForTheOrderTotalAndBoundToTheOrder(): void
    {
        $order = $this->order(BillingCycle::ONE_TIME);
        $customers = new class {
            public function search(): object
            {
                return (object) ['data' => [\Stripe\Customer::constructFrom(['id' => 'cus_test'])]];
            }
        };
        $created = null;
        $intents = new class ($created) {
            /** @param array<string, mixed>|null $created */
            public function __construct(private ?array &$created)
            {
            }

            /** @param array<string, mixed> $params */
            public function create(array $params): PaymentIntent
            {
                $this->created = $params;

                return PaymentIntent::constructFrom(['id' => 'pi_test', 'client_secret' => 'pi_test_secret_value']);
            }
        };

        $token = $this->gateway(['customers' => $customers, 'paymentIntents' => $intents])->purchase($order);

        self::assertSame('pi_test_secret_value', $token->value);
        self::assertSame(self::AMOUNT, $created['amount']);
        self::assertSame('USD', $created['currency']);
        self::assertSame('cus_test', $created['customer']);
        self::assertSame((string) $order->getId()->getValue(), $created['metadata']['order_id']);
    }

    public function testCancellationIsSentOnceWithAStableIdempotencyKey(): void
    {
        $subscription = new class {
            public string $status = 'active';

            /** @var list<array<string, mixed>> */
            public array $cancellations = [];

            /**
             * @param array<string, mixed> $params
             * @param array<string, mixed> $options
             */
            public function cancel(array $params, array $options): void
            {
                $this->cancellations[] = $options;
                $this->status = 'canceled';
            }
        };
        $gateway = $this->gateway(['subscriptions' => $this->service($subscription)]);

        $gateway->cancelSubscription('sub_test');
        // A replay finds the subscription already canceled and sends nothing.
        $gateway->cancelSubscription('sub_test');

        self::assertCount(1, $subscription->cancellations);
        self::assertSame(
            hash('sha256', 'avatawork.subscription.cancel.sub_test'),
            $subscription->cancellations[0]['idempotency_key'],
        );
    }

    public function testCancellationRefusedByTheProviderIsReported(): void
    {
        $failing = new class {
            public function retrieve(): never
            {
                throw new ApiConnectionException('Could not connect to Stripe');
            }
        };

        $this->expectException(PaymentException::class);

        $this->gateway(['subscriptions' => $failing])->cancelSubscription('sub_test');
    }

    /** @param array<string, object> $services */
    private function gateway(array $services): Stripe
    {
        $client = new class ($services) extends Client {
            /** @param array<string, object> $services */
            public function __construct(private array $services)
            {
            }

            public function __get($name)
            {
                return $this->services[$name];
            }
        };

        // No target currency: the order is charged in its own currency.
        return new Stripe($client, new Helper($this->createStub(ExchangeInterface::class)), true);
    }

    /** A Stripe service that answers one object and records the call. */
    private function service(object $answer): object
    {
        return new class ($answer, $this->calls) {
            /** @param list<array{string, mixed}> $calls */
            public function __construct(private object $answer, private array &$calls)
            {
            }

            public function retrieve(mixed $id = null): object
            {
                $this->calls[] = ['retrieve', $id];

                return $this->answer;
            }
        };
    }

    /** @param array<string, mixed> $changes */
    private function intent(OrderEntity $order, array $changes = []): object
    {
        return $this->service(PaymentIntent::constructFrom($this->intentData($order, $changes)));
    }

    /**
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function intentData(OrderEntity $order, array $changes = []): array
    {
        return $changes + [
            'id' => 'pi_test',
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'amount' => self::AMOUNT,
            'currency' => 'usd',
            'metadata' => ['order_id' => (string) $order->getId()->getValue()],
            'latest_charge' => ['id' => 'ch_test'],
        ];
    }

    /** @return array<string, mixed> */
    private function subscription(OrderEntity $order, string $status, string $id = 'sub_test'): array
    {
        return [
            'id' => $id,
            'object' => 'subscription',
            'status' => $status,
            'metadata' => ['order_id' => (string) $order->getId()->getValue()],
        ];
    }

    /**
     * @param array<string, mixed>|null $intent
     * @param array<string, mixed>|null $subscription
     */
    private function session(string $status, string $mode, ?array $intent, ?array $subscription = null): Session
    {
        return Session::constructFrom([
            'id' => 'cs_test',
            'status' => $status,
            'mode' => $mode,
            'payment_intent' => $intent,
            'subscription' => $subscription,
        ]);
    }

    private function order(BillingCycle $cycle): OrderEntity
    {
        [, $workspace] = Fixtures::userAndWorkspace();

        return new OrderEntity(
            $workspace,
            new PlanEntity(new Title('Avatawork plan'), new Price(self::AMOUNT), $cycle),
            CurrencyCode::USD,
        );
    }
}
