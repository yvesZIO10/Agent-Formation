<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Application\Commands\CancelSubscriptionCommand;
use Billing\Application\Commands\ReadSubscriptionCommand;
use Billing\Application\Commands\RecordSubscriptionPaymentCommand;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Exceptions\SubscriptionNotFoundException;
use Billing\Domain\ValueObjects\ExternalId;
use Billing\Domain\ValueObjects\SubscriptionPaymentOutcome;
use Billing\Infrastructure\Payments\Gateways\PayPal\Client as PayPalClient;
use Billing\Infrastructure\Payments\Gateways\PayPal\WebhookRequestHandler as PayPalWebhook;
use Billing\Infrastructure\Payments\Gateways\Stripe\WebhookRequestHandler as StripeWebhook;
use Billing\Domain\Entities\PaymentWebhookEventEntity;
use Billing\Domain\Repositories\PaymentWebhookEventRepositoryInterface;
use Billing\Infrastructure\Payments\PaymentModeSelector;
use Billing\Infrastructure\Payments\WebhookEventRegistry;
use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Psr\Http\Message\ResponseInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

/**
 * US-103: a payment webhook acts only when the provider signed it, and the
 * same event delivered twice has the same effect as once. Providers are
 * simulated: nothing leaves the test.
 */
final class PaymentWebhookEventsTest extends TestCase
{
    private const STRIPE_SECRET = 'whsec_test_only_secret';
    private const SUBSCRIPTION = 'sub_1TestOnlySubscription';

    /** @var list<object> Commands sent to the application. */
    private array $commands = [];

    public function testStripeCancellationSignedByTheProviderCancelsTheSubscription(): void
    {
        $this->stripe()->handle($this->stripeRequest($this->stripeEvent('customer.subscription.deleted', 'canceled')));

        self::assertCount(2, $this->commands);
        self::assertInstanceOf(ReadSubscriptionCommand::class, $this->commands[0]);
        self::assertSame('stripe', $this->commands[0]->gateway->value);
        self::assertSame(self::SUBSCRIPTION, $this->commands[0]->externalId->value);
        self::assertInstanceOf(CancelSubscriptionCommand::class, $this->commands[1]);
    }

    /**
     * C2-34: Stripe retries a delivery it believes lost. The event id is
     * remembered, so the second delivery is acknowledged without acting.
     * Before this correction the handler kept no state and acted twice.
     */
    public function testStripeEventDeliveredTwiceIsAppliedOnce(): void
    {
        $payload = $this->stripeEvent('customer.subscription.deleted', 'canceled');
        $handler = $this->stripe(registry: $this->registry());

        $handler->handle($this->stripeRequest($payload));
        $handler->handle($this->stripeRequest($payload));

        self::assertCount(1, $this->cancellations());
    }

    public function testTwoDifferentStripeEventsAreBothApplied(): void
    {
        $handler = $this->stripe(registry: $this->registry());

        foreach (['evt_1', 'evt_2'] as $eventId) {
            $handler->handle(
                $this->stripeRequest($this->stripeEvent('customer.subscription.deleted', 'canceled', $eventId)),
            );
        }

        self::assertCount(2, $this->cancellations());
    }

    public function testTheSameEventIdOfAnotherGatewayIsNotADuplicate(): void
    {
        $registry = $this->registry();
        $registry->isNew('paypal', 'evt_test');

        $this->stripe(registry: $registry)
            ->handle($this->stripeRequest($this->stripeEvent('customer.subscription.deleted', 'canceled')));

        self::assertCount(1, $this->cancellations());
    }

    public function testAForgedStripeDeliveryIsNotRememberedAsProcessed(): void
    {
        $registry = $this->registry();
        $payload = $this->stripeEvent('customer.subscription.deleted', 'canceled');
        $handler = $this->stripe(registry: $registry);

        try {
            $forged = self::stripeSignature($payload, time(), 'whsec_attacker');
            $handler->handle($this->stripeRequest($payload, $forged));
        } catch (HttpException) {
        }
        $handler->handle($this->stripeRequest($payload));

        self::assertCount(1, $this->cancellations(), 'the genuine delivery after a forged one must be applied');
    }

    public function testPayPalEventDeliveredTwiceIsAppliedOnce(): void
    {
        $sent = null;
        $verified = new JsonResponse(['verification_status' => 'SUCCESS']);
        $handler = $this->payPal($verified, $sent, registry: $this->registry());
        $payload = $this->payPalEvent('BILLING.SUBSCRIPTION.CANCELLED');

        $handler->handle($this->payPalRequest($payload));
        $handler->handle($this->payPalRequest($payload));

        self::assertCount(1, $this->cancellations());
    }

    public function testAPayPalEventWithoutAnIdIsRefused(): void
    {
        $client = $this->createMock(PayPalClient::class);
        $client->expects(self::never())->method('sendRequest');
        $handler = new PayPalWebhook(
            $this->dispatcher(true),
            $client,
            new PaymentModeSelector(),
            true,
            sandboxWebhookId: 'WH-test',
        );

        $this->expectException(HttpException::class);

        $handler->handle($this->payPalRequest(json_encode([
            'event_type' => 'BILLING.SUBSCRIPTION.CANCELLED',
            'resource' => ['id' => 'I-SUBSCRIPTION123'],
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * C2-30: a live subscription is never cancelled by an update, but its
     * status says whether the current period is paid.
     *
     * @dataProvider stripeStatusesThatKeepTheSubscription
     */
    public function testStripeUpdateOfALiveSubscriptionRecordsThePaymentOutcomeAndCancelsNothing(
        string $status,
        SubscriptionPaymentOutcome $outcome,
    ): void {
        $this->stripe()->handle(
            $this->stripeRequest($this->stripeEvent('customer.subscription.updated', $status)),
        );

        self::assertCount(2, $this->commands);
        self::assertInstanceOf(ReadSubscriptionCommand::class, $this->commands[0]);
        self::assertRecordedOutcome($this->commands[1], $outcome);
    }

    /** @return iterable<string, array{string, SubscriptionPaymentOutcome}> */
    public static function stripeStatusesThatKeepTheSubscription(): iterable
    {
        yield 'active' => ['active', SubscriptionPaymentOutcome::PAID];
        yield 'trialing' => ['trialing', SubscriptionPaymentOutcome::PAID];
        yield 'past due' => ['past_due', SubscriptionPaymentOutcome::FAILED];
        yield 'unpaid' => ['unpaid', SubscriptionPaymentOutcome::FAILED];
    }

    public function testStripeUpdateToAStatusWithoutPaymentMeaningRecordsNothing(): void
    {
        $this->stripe()->handle(
            $this->stripeRequest($this->stripeEvent('customer.subscription.updated', 'incomplete')),
        );

        self::assertCount(1, $this->commands);
    }

    /**
     * C2-30: the invoice events of a subscription record whether the period
     * is paid. Before this correction they were ignored and an unpaid
     * subscription kept receiving its credits.
     *
     * @dataProvider stripeInvoiceEventsWithAPaymentOutcome
     */
    public function testStripeInvoiceEventRecordsThePaymentOutcomeOfTheSubscription(
        string $type,
        SubscriptionPaymentOutcome $outcome,
    ): void {
        $this->stripe()->handle(
            $this->stripeRequest($this->stripeInvoiceEvent($type, self::SUBSCRIPTION)),
        );

        self::assertCount(2, $this->commands);
        self::assertInstanceOf(ReadSubscriptionCommand::class, $this->commands[0]);
        self::assertSame(self::SUBSCRIPTION, $this->commands[0]->externalId->value);
        self::assertRecordedOutcome($this->commands[1], $outcome);
    }

    /** @return iterable<string, array{string, SubscriptionPaymentOutcome}> */
    public static function stripeInvoiceEventsWithAPaymentOutcome(): iterable
    {
        yield 'payment failed' => ['invoice.payment_failed', SubscriptionPaymentOutcome::FAILED];
        yield 'invoice paid' => ['invoice.paid', SubscriptionPaymentOutcome::PAID];
        yield 'payment succeeded' => ['invoice.payment_succeeded', SubscriptionPaymentOutcome::PAID];
    }

    public function testStripeInvoiceWithAnExpandedSubscriptionIsReadByItsId(): void
    {
        $this->stripe()->handle($this->stripeRequest(
            $this->stripeInvoiceEvent(
                'invoice.payment_failed',
                ['id' => self::SUBSCRIPTION, 'object' => 'subscription'],
            ),
        ));

        self::assertSame(self::SUBSCRIPTION, $this->commands[0]->externalId->value);
        self::assertRecordedOutcome($this->commands[1], SubscriptionPaymentOutcome::FAILED);
    }

    /** Relecture du 15/10 : depuis l'API 2025-03-31, l'abonnement d'une facture est sous parent.subscription_details. */
    public function testStripeInvoiceOfARecentApiVersionIsReadFromItsParent(): void
    {
        $invoice = ['id' => 'in_test', 'object' => 'invoice', 'parent' => [
            'type' => 'subscription_details',
            'subscription_details' => ['subscription' => self::SUBSCRIPTION],
        ]];
        $this->stripe()->handle($this->stripeRequest(json_encode([
            'id' => 'evt_basil', 'object' => 'event', 'type' => 'invoice.payment_failed', 'created' => 1792000000,
            'data' => ['object' => $invoice],
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(self::SUBSCRIPTION, $this->commands[0]->externalId->value);
        self::assertRecordedOutcome($this->commands[1], SubscriptionPaymentOutcome::FAILED);
        self::assertSame(1792000000, $this->commands[1]->reportedAt?->getTimestamp());
    }

    public function testStripeInvoiceWithoutASubscriptionRecordsNothing(): void
    {
        $this->stripe()->handle(
            $this->stripeRequest($this->stripeInvoiceEvent('invoice.payment_failed', null)),
        );

        self::assertSame([], $this->commands);
    }

    public function testStripeInvoiceOfAnUnknownSubscriptionRecordsNothing(): void
    {
        $this->stripe(known: false)->handle(
            $this->stripeRequest($this->stripeInvoiceEvent('invoice.payment_failed', self::SUBSCRIPTION)),
        );

        self::assertCount(1, $this->commands);
    }

    public function testStripeExpiredIncompleteSubscriptionIsCancelled(): void
    {
        $this->stripe()->handle(
            $this->stripeRequest($this->stripeEvent('customer.subscription.updated', 'incomplete_expired')),
        );

        self::assertInstanceOf(CancelSubscriptionCommand::class, $this->commands[1]);
    }

    public function testStripeEventForAnUnknownSubscriptionIsIgnored(): void
    {
        $this->stripe(known: false)->handle(
            $this->stripeRequest($this->stripeEvent('customer.subscription.deleted', 'canceled')),
        );

        self::assertCount(1, $this->commands);
    }

    /** @dataProvider stripeEventsWithoutEffect */
    public function testStripeEventsThatCarryNoDecisionChangeNothing(string $type): void
    {
        $this->stripe()->handle(
            $this->stripeRequest($this->stripeInvoiceEvent($type, self::SUBSCRIPTION)),
        );

        self::assertSame([], $this->commands);
    }

    /** @return iterable<string, array{string}> */
    public static function stripeEventsWithoutEffect(): iterable
    {
        yield 'invoice created' => ['invoice.created'];
        yield 'invoice voided' => ['invoice.voided'];
        yield 'payment intent succeeded' => ['payment_intent.succeeded'];
        yield 'checkout completed' => ['checkout.session.completed'];
    }

    /** @dataProvider forgedStripeDeliveries */
    public function testStripeForgedOrStaleDeliveryIsRefusedBeforeAnyEffect(string $payload, string $signature): void
    {
        try {
            $this->stripe()->handle($this->stripeRequest($payload, $signature));
            self::fail('A forged Stripe webhook was accepted.');
        } catch (HttpException $exception) {
            self::assertSame(StatusCode::BAD_REQUEST, $exception->statusCode);
        }

        self::assertSame([], $this->commands);
    }

    /** @return iterable<string, array{string, string}> */
    public static function forgedStripeDeliveries(): iterable
    {
        $payload = self::stripeEvent('customer.subscription.deleted', 'canceled');
        $now = time();

        yield 'signed with another secret' => [$payload, self::stripeSignature($payload, $now, 'whsec_attacker')];
        yield 'payload changed after signature' => [
            str_replace(self::SUBSCRIPTION, 'sub_victim', $payload),
            self::stripeSignature($payload, $now, self::STRIPE_SECRET),
        ];
        yield 'replayed after the tolerance' => [$payload, self::stripeSignature($payload, $now - 3600, self::STRIPE_SECRET)];
        yield 'signature without timestamp' => [$payload, 'v1=' . hash_hmac('sha256', $payload, self::STRIPE_SECRET)];
        yield 'garbage signature' => [$payload, 'not-a-signature'];
        yield 'signed payload that is not json' => ['not json', self::stripeSignature('not json', $now, self::STRIPE_SECRET)];
    }

    public function testStripeDeliveryWithoutSignatureIsRefused(): void
    {
        $request = (new ServerRequest())->withBody(
            (new StreamFactory())->createStream(self::stripeEvent('customer.subscription.deleted', 'canceled')),
        );

        try {
            $this->stripe()->handle($request);
            self::fail('An unsigned Stripe webhook was accepted.');
        } catch (HttpException $exception) {
            self::assertSame(StatusCode::BAD_REQUEST, $exception->statusCode);
        }

        self::assertSame([], $this->commands);
    }

    public function testStripeWithoutConfiguredSecretFailsClosed(): void
    {
        $handler = new StripeWebhook($this->dispatcher(true), new PaymentModeSelector());
        $payload = self::stripeEvent('customer.subscription.deleted', 'canceled');

        try {
            $handler->handle($this->stripeRequest($payload));
            self::fail('A Stripe webhook was accepted without a configured secret.');
        } catch (HttpException $exception) {
            self::assertSame(StatusCode::INTERNAL_SERVER_ERROR, $exception->statusCode);
        }

        self::assertSame([], $this->commands);
    }

    public function testStripeTestSecretIsNotAcceptedInLiveMode(): void
    {
        $handler = new StripeWebhook(
            $this->dispatcher(true),
            new PaymentModeSelector(),
            'live',
            self::STRIPE_SECRET,
            'whsec_live_only_secret',
        );

        $this->expectException(HttpException::class);

        $handler->handle($this->stripeRequest(self::stripeEvent('customer.subscription.deleted', 'canceled')));
    }

    public function testPayPalCancellationVerifiedByTheProviderCancelsTheSubscription(): void
    {
        $verification = null;
        $handler = $this->payPal(new JsonResponse(['verification_status' => 'SUCCESS']), $verification);

        $handler->handle($this->payPalRequest($this->payPalEvent('BILLING.SUBSCRIPTION.CANCELLED')));

        self::assertSame('WH-test', $verification['webhook_id']);
        self::assertSame('transmission-1', $verification['transmission_id']);
        self::assertSame('signature-of-paypal', $verification['transmission_sig']);
        self::assertSame('I-SUBSCRIPTION123', $verification['webhook_event']['resource']['id']);
        self::assertInstanceOf(ReadSubscriptionCommand::class, $this->commands[0]);
        self::assertSame('paypal', $this->commands[0]->gateway->value);
        self::assertInstanceOf(CancelSubscriptionCommand::class, $this->commands[1]);
    }

    /** @dataProvider refusedPayPalVerifications */
    public function testPayPalEventNotConfirmedByTheProviderIsRefused(ResponseInterface $verification): void
    {
        $sent = null;
        $handler = $this->payPal($verification, $sent);

        try {
            $handler->handle($this->payPalRequest($this->payPalEvent('BILLING.SUBSCRIPTION.CANCELLED')));
            self::fail('A PayPal webhook was accepted without the confirmation of the provider.');
        } catch (HttpException $exception) {
            self::assertSame(StatusCode::BAD_REQUEST, $exception->statusCode);
        }

        self::assertSame([], $this->commands);
    }

    /** @return iterable<string, array{ResponseInterface}> */
    public static function refusedPayPalVerifications(): iterable
    {
        yield 'verification failed' => [new JsonResponse(['verification_status' => 'FAILURE'])];
        yield 'provider error' => [new JsonResponse(['verification_status' => 'SUCCESS'], 500)];
        yield 'answer without verdict' => [new JsonResponse(['name' => 'ok'])];
        yield 'answer that is not an object' => [new JsonResponse('SUCCESS')];
    }

    /** @dataProvider malformedPayPalPayloads */
    public function testPayPalMalformedEventIsRefusedBeforeAskingTheProvider(string $payload): void
    {
        $client = $this->createMock(PayPalClient::class);
        $client->expects(self::never())->method('sendRequest');
        $handler = new PayPalWebhook($this->dispatcher(true), $client, new PaymentModeSelector(), true, sandboxWebhookId: 'WH-test');

        try {
            $handler->handle($this->payPalRequest($payload));
            self::fail('A malformed PayPal webhook was accepted.');
        } catch (HttpException $exception) {
            self::assertSame(StatusCode::BAD_REQUEST, $exception->statusCode);
        }

        self::assertSame([], $this->commands);
    }

    /** @return iterable<string, array{string}> */
    public static function malformedPayPalPayloads(): iterable
    {
        yield 'not json' => ['not json'];
        yield 'no event type' => ['{"resource":{"id":"I-1"}}'];
        yield 'no resource' => ['{"event_type":"BILLING.SUBSCRIPTION.CANCELLED"}'];
        yield 'resource is a string' => ['{"event_type":"BILLING.SUBSCRIPTION.CANCELLED","resource":"I-1"}'];
        yield 'event type is a list' => ['{"event_type":["BILLING.SUBSCRIPTION.CANCELLED"],"resource":{"id":"I-1"}}'];
        yield 'oversized event type' => ['{"event_type":"' . str_repeat('A', 151) . '","resource":{"id":"I-1"}}'];
    }

    /** @dataProvider requiredPayPalHeaders */
    public function testPayPalDeliveryWithoutATransmissionHeaderIsRefused(string $header): void
    {
        $client = $this->createMock(PayPalClient::class);
        $client->expects(self::never())->method('sendRequest');
        $handler = new PayPalWebhook($this->dispatcher(true), $client, new PaymentModeSelector(), true, sandboxWebhookId: 'WH-test');

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Missing ' . $header . ' header');

        $handler->handle(
            $this->payPalRequest($this->payPalEvent('BILLING.SUBSCRIPTION.CANCELLED'))->withoutHeader($header),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function requiredPayPalHeaders(): iterable
    {
        yield 'algorithm' => ['PAYPAL-AUTH-ALGO'];
        yield 'certificate' => ['PAYPAL-CERT-URL'];
        yield 'transmission id' => ['PAYPAL-TRANSMISSION-ID'];
        yield 'transmission time' => ['PAYPAL-TRANSMISSION-TIME'];
    }

    public function testPayPalDisabledOrWithoutWebhookIdFailsClosed(): void
    {
        $client = $this->createMock(PayPalClient::class);
        $client->expects(self::never())->method('sendRequest');
        $request = $this->payPalRequest($this->payPalEvent('BILLING.SUBSCRIPTION.CANCELLED'));

        foreach (
            [
                new PayPalWebhook($this->dispatcher(true), $client, new PaymentModeSelector(), false, sandboxWebhookId: 'WH-test'),
                new PayPalWebhook($this->dispatcher(true), $client, new PaymentModeSelector(), true),
            ] as $handler
        ) {
            try {
                $handler->handle($request);
                self::fail('A PayPal webhook was accepted by an unconfigured gateway.');
            } catch (HttpException) {
                self::assertSame([], $this->commands);
            }
        }
    }

    public function testPayPalEventsThatCarryNoDecisionChangeNothing(): void
    {
        $sent = null;
        $handler = $this->payPal(new JsonResponse(['verification_status' => 'SUCCESS']), $sent);

        $handler->handle($this->payPalRequest($this->payPalEvent('INVOICING.INVOICE.PAID')));
        // A sale without a billing agreement is a one-time payment, not a
        // subscription charge.
        $handler->handle($this->payPalRequest($this->payPalEvent('PAYMENT.SALE.COMPLETED')));
        $handler->handle($this->payPalRequest($this->payPalEvent('BILLING.SUBSCRIPTION.UPDATED')));

        self::assertSame([], $this->commands);
    }

    /**
     * C2-30: PayPal reports failed, suspended and reactivated subscriptions,
     * and each recurring sale names its subscription.
     *
     * @dataProvider payPalEventsWithAPaymentOutcome
     */
    public function testPayPalEventRecordsThePaymentOutcomeOfTheSubscription(
        string $type,
        array $resource,
        SubscriptionPaymentOutcome $outcome,
    ): void {
        $sent = null;
        $handler = $this->payPal(new JsonResponse(['verification_status' => 'SUCCESS']), $sent);

        $handler->handle($this->payPalRequest($this->payPalEvent($type, $resource)));

        self::assertCount(2, $this->commands);
        self::assertInstanceOf(ReadSubscriptionCommand::class, $this->commands[0]);
        self::assertSame('paypal', $this->commands[0]->gateway->value);
        self::assertSame('I-SUBSCRIPTION123', $this->commands[0]->externalId->value);
        self::assertRecordedOutcome($this->commands[1], $outcome);
    }

    /** @return iterable<string, array{string, array<string, string>, SubscriptionPaymentOutcome}> */
    public static function payPalEventsWithAPaymentOutcome(): iterable
    {
        $subscription = ['id' => 'I-SUBSCRIPTION123'];
        $sale = ['id' => 'SALE-1', 'billing_agreement_id' => 'I-SUBSCRIPTION123'];

        $failed = SubscriptionPaymentOutcome::FAILED;
        $paid = SubscriptionPaymentOutcome::PAID;

        yield 'payment failed' => ['BILLING.SUBSCRIPTION.PAYMENT.FAILED', $subscription, $failed];
        yield 'suspended' => ['BILLING.SUBSCRIPTION.SUSPENDED', $subscription, $failed];
        yield 'activated' => ['BILLING.SUBSCRIPTION.ACTIVATED', $subscription, $paid];
        yield 'reactivated' => ['BILLING.SUBSCRIPTION.RE-ACTIVATED', $subscription, $paid];
        yield 'recurring sale completed' => ['PAYMENT.SALE.COMPLETED', $sale, $paid];
    }

    public function testPayPalPaymentFailureOfAnUnknownSubscriptionRecordsNothing(): void
    {
        $sent = null;
        $handler = $this->payPal(new JsonResponse(['verification_status' => 'SUCCESS']), $sent, known: false);

        $handler->handle(
            $this->payPalRequest($this->payPalEvent('BILLING.SUBSCRIPTION.PAYMENT.FAILED')),
        );

        self::assertCount(1, $this->commands);
    }

    public function testPayPalEventForAnUnknownSubscriptionIsIgnored(): void
    {
        $sent = null;
        $handler = $this->payPal(new JsonResponse(['verification_status' => 'SUCCESS']), $sent, known: false);

        $handler->handle($this->payPalRequest($this->payPalEvent('BILLING.SUBSCRIPTION.CANCELLED')));

        self::assertCount(1, $this->commands);
    }

    private static function assertRecordedOutcome(
        object $command,
        SubscriptionPaymentOutcome $outcome,
    ): void {
        self::assertInstanceOf(RecordSubscriptionPaymentCommand::class, $command);
        self::assertSame($outcome, $command->outcome);
        self::assertInstanceOf(SubscriptionEntity::class, $command->subscription);
    }

    /** @return list<CancelSubscriptionCommand> */
    private function cancellations(): array
    {
        return array_values(array_filter(
            $this->commands,
            static fn (object $command): bool => $command instanceof CancelSubscriptionCommand,
        ));
    }

    /** A registry over an in-memory repository: what the database does, without it. */
    private function registry(): WebhookEventRegistry
    {
        $repository = $this->createMock(PaymentWebhookEventRepositoryInterface::class);
        $seen = [];
        $repository->method('has')->willReturnCallback(
            static function (string $gateway, string $eventId) use (&$seen): bool {
                return isset($seen[$gateway . "\0" . $eventId]);
            },
        );
        $repository->method('add')->willReturnCallback(
            static function (PaymentWebhookEventEntity $event) use (&$seen, $repository) {
                $seen[$event->getGateway() . "\0" . $event->getEventId()] = true;

                return $repository;
            },
        );

        return new WebhookEventRegistry($repository);
    }

    private function stripe(bool $known = true, ?WebhookEventRegistry $registry = null): StripeWebhook
    {
        return new StripeWebhook(
            $this->dispatcher($known),
            new PaymentModeSelector(),
            testSecret: self::STRIPE_SECRET,
            events: $registry,
        );
    }

    /** @param array<string, mixed>|null $verification Body sent to the provider, by reference. */
    private function payPal(
        ResponseInterface $answer,
        ?array &$verification,
        bool $known = true,
        ?WebhookEventRegistry $registry = null,
    ): PayPalWebhook {
        $client = $this->createMock(PayPalClient::class);
        $client->method('sendRequest')->willReturnCallback(
            static function (string $method, string $path, array $body) use ($answer, &$verification): ResponseInterface {
                self::assertSame('POST', $method);
                self::assertSame('/v1/notifications/verify-webhook-signature', $path);
                $verification = $body;
                $answer->getBody()->rewind();

                return $answer;
            },
        );

        return new PayPalWebhook(
            $this->dispatcher($known),
            $client,
            new PaymentModeSelector(),
            true,
            sandboxWebhookId: 'WH-test',
            events: $registry,
        );
    }

    private function dispatcher(bool $known): Dispatcher
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $command) use ($known): mixed {
            $this->commands[] = $command;
            if (!$command instanceof ReadSubscriptionCommand) {
                return null;
            }
            if (!$known) {
                throw new SubscriptionNotFoundException(new ExternalId('unknown'), $command->gateway);
            }

            return $this->createStub(SubscriptionEntity::class);
        });

        return $dispatcher;
    }

    private function stripeRequest(string $payload, ?string $signature = null): ServerRequest
    {
        return (new ServerRequest())
            ->withHeader('Stripe-Signature', $signature ?? self::stripeSignature($payload, time(), self::STRIPE_SECRET))
            ->withBody((new StreamFactory())->createStream($payload));
    }

    private static function stripeSignature(string $payload, int $timestamp, string $secret): string
    {
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
    }

    private static function stripeEvent(string $type, string $status, string $eventId = 'evt_test'): string
    {
        return json_encode([
            'id' => $eventId,
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => ['id' => self::SUBSCRIPTION, 'object' => 'subscription', 'status' => $status]],
        ], JSON_THROW_ON_ERROR);
    }

    /** @param string|array<string, string>|null $subscription The invoice's subscription reference. */
    private static function stripeInvoiceEvent(string $type, string|array|null $subscription): string
    {
        $invoice = ['id' => 'in_test', 'object' => 'invoice', 'subscription' => $subscription];

        return json_encode([
            'id' => 'evt_test',
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => $invoice],
        ], JSON_THROW_ON_ERROR);
    }

    private function payPalRequest(string $payload): ServerRequest
    {
        return (new ServerRequest())
            ->withHeader('PAYPAL-AUTH-ALGO', 'SHA256withRSA')
            ->withHeader('PAYPAL-CERT-URL', 'https://api.paypal.com/v1/notifications/certs/CERT-test')
            ->withHeader('PAYPAL-TRANSMISSION-ID', 'transmission-1')
            ->withHeader('PAYPAL-TRANSMISSION-SIG', 'signature-of-paypal')
            ->withHeader('PAYPAL-TRANSMISSION-TIME', '2026-09-30T10:00:00Z')
            ->withBody((new StreamFactory())->createStream($payload));
    }

    /** @param array<string, string> $resource */
    private function payPalEvent(string $type, array $resource = ['id' => 'I-SUBSCRIPTION123']): string
    {
        return json_encode([
            'id' => 'WH-EVENT-1',
            'event_type' => $type,
            'resource' => $resource,
        ], JSON_THROW_ON_ERROR);
    }
}
