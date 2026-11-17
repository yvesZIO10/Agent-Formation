<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments\Paystack;

use Billing\Application\Services\OrderPaymentService;
use Billing\Application\Services\SubscriptionRenewalService;
use Billing\Domain\Exceptions\OrderNotFoundException;
use Billing\Domain\Repositories\PaymentWebhookEventRepositoryInterface;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Exceptions\WebhookException;
use Billing\Infrastructure\Payments\WebhookEventRegistry;
use Billing\Infrastructure\Payments\WebhookHandlerInterface;
use JsonException;
use Learning\Application\Payouts;
use Learning\Application\Purchases;
use Learning\Application\Refunds;
use Override;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Paystack sends a charge.success, repeated until it gets a 200 and in no
 * promised order. The event only says « go and look »: the payment is read
 * from the verification API, and applied at most once by the state of the
 * order or of the renewal in flight. Its signature comes first, and nothing
 * is parsed before it holds.
 */
class PaystackWebhookHandler implements WebhookHandlerInterface
{
    private const MAX_BYTES = 1_048_576;

    public function __construct(
        private PaystackClient $client,
        private OrderPaymentService $orders,
        private SubscriptionRenewalService $renewals,
        private PaymentWebhookEventRepositoryInterface $events,
        private WebhookEventRegistry $registry,
        private Purchases $purchases,
        private Refunds $refunds,
        private Payouts $payouts,
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): void
    {
        $body = (string) $request->getBody();
        $this->assertSigned($body, $request->getHeaderLine('X-Paystack-Signature'));

        try {
            $event = json_decode($body, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new WebhookException('Invalid Paystack event', previous: $error);
        }

        // Paystack gives no event id: a repetition is the same signed body.
        $id = hash('sha256', $body);
        if ($this->events->has(Paystack::LOOKUP_KEY, $id)) {
            return;
        }

        try {
            if (($event->event ?? null) === 'charge.success') {
                $this->paid($event->data->reference ?? null);
            }
            // A payout of the market place, done, failed or reversed at Paystack (PR 5).
            if (in_array($event->event ?? null, ['transfer.success', 'transfer.failed', 'transfer.reversed'], true)) {
                $this->payouts->settled($event->data->reference ?? null, (string) $event->event, $event->data->reason ?? null);
            }
            // A refund of the market place, done or failed at Paystack.
            if (in_array($event->event ?? null, ['refund.processed', 'refund.failed'], true)) {
                $this->refunds->settled($event->data->id ?? null, $event->event === 'refund.processed');
            }
        } catch (PaymentException $error) {
            // No 200: Paystack retries, and the event is not recorded as seen.
            throw new WebhookException('Paystack event not applied', previous: $error);
        }

        // Last, so that an event that failed halfway is applied by its retry.
        $this->registry->isNew(Paystack::LOOKUP_KEY, $id);
    }

    private function assertSigned(string $body, string $signature): void
    {
        $secret = $this->client->secretKey();

        if (
            $secret === ''
            || strlen($body) > self::MAX_BYTES
            || !hash_equals(hash_hmac('sha512', $body, $secret), strtolower($signature))
        ) {
            throw new WebhookException('Invalid Paystack signature');
        }
    }

    private function paid(mixed $reference): void
    {
        if (!is_string($reference)) {
            return;
        }

        // A purchase of the market place (lot 6, palier 6, PR 3).
        if (preg_match('/\Abuy-([0-9a-f-]{36})\z/D', $reference, $match) === 1) {
            $this->purchases->settle($match[1]);
            return;
        }

        if (str_starts_with($reference, 'ren-')) {
            $this->renewals->settle($reference);
            return;
        }

        if (preg_match('/\Aord-([0-9a-f-]{36})\z/D', $reference, $match) === 1) {
            try {
                $this->orders->completeOnlinePayment($match[1], Paystack::LOOKUP_KEY, []);
            } catch (OrderNotFoundException) {
                // Not one of ours: the Paystack account may serve something else.
            }
        }
    }
}
