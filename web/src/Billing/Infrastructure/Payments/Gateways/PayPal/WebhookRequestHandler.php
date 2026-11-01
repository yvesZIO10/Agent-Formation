<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments\Gateways\PayPal;

use Billing\Infrastructure\Payments\PaymentModeSelector;
use Billing\Infrastructure\Payments\SubscriptionWebhookActions;
use Billing\Infrastructure\Payments\WebhookEventRegistry;
use Billing\Infrastructure\Payments\WebhookHandlerInterface;
use Easy\Container\Attributes\Inject;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

class WebhookRequestHandler implements WebhookHandlerInterface
{
    /**
     * Subscription events that tell whether the current period is paid
     * (C2-30): a failed or suspended subscription earns no credits until
     * PayPal reports it active again.
     */
    private const SUBSCRIPTION_OUTCOMES = [
        'BILLING.SUBSCRIPTION.ACTIVATED' => SubscriptionWebhookActions::PAID,
        'BILLING.SUBSCRIPTION.RE-ACTIVATED' => SubscriptionWebhookActions::PAID,
        'BILLING.SUBSCRIPTION.PAYMENT.FAILED' => SubscriptionWebhookActions::FAILED,
        'BILLING.SUBSCRIPTION.SUSPENDED' => SubscriptionWebhookActions::FAILED,
    ];

    private PayPalWebhookRequestValidator $validator;

    private SubscriptionWebhookActions $subscriptions;

    public function __construct(
        Dispatcher $dispatcher,
        Client $client,
        PaymentModeSelector $modeSelector,
        #[Inject('option.paypal.is_enabled')]
        bool $isEnabled = false,
        #[Inject('option.paypal.mode')]
        ?string $mode = 'sandbox',
        #[Inject('option.paypal.sandbox.webhook_id')]
        ?string $sandboxWebhookId = null,
        #[Inject('option.paypal.live.webhook_id')]
        ?string $liveWebhookId = null,
        private ?WebhookEventRegistry $events = null,
    ) {
        $webhookId = $modeSelector->select(
            $mode,
            [
                'sandbox' => $sandboxWebhookId,
                'live' => $liveWebhookId,
            ],
            'sandbox'
        );
        $errorMessage = $isEnabled ? null : 'PayPal is not enabled';
        $this->validator = new PayPalWebhookRequestValidator(
            $client,
            $webhookId,
            $errorMessage,
        );
        $this->subscriptions = new SubscriptionWebhookActions($dispatcher);
    }

    public function handle(ServerRequestInterface $request): void
    {
        $event = $this->validator->validate($request);

        if ($this->isRepeated($event)) {
            return;
        }

        $resource = $event->resource;
        $type = $event->event_type;

        switch ($type) {
            case 'INVOICING.INVOICE.CANCELLED':
            case 'INVOICING.INVOICE.CREATED':
            case 'INVOICING.INVOICE.PAID':
            case 'INVOICING.INVOICE.REFUNDED':
            case 'INVOICING.INVOICE.SCHEDULED':
            case 'INVOICING.INVOICE.UPDATED':
                $this->saveInvoice($resource);
                break;

            case 'BILLING.SUBSCRIPTION.CANCELLED':
                $this->cancelSubscription($resource);
                break;

            default:
                $this->recordPayment($type, $resource, $this->reportedAt($event));
                break;
        }
    }

    /**
     * A delivery PayPal repeats is acknowledged without acting again
     * (C2-34). Without a registry (tests), every delivery is new.
     */
    private function isRepeated(object $event): bool
    {
        return $this->events !== null && !$this->events->isNew('paypal', (string) $event->id);
    }

    private function saveInvoice(object $resoource)
    {
    }

    /** The events that say whether a subscription charge was paid (C2-30). */
    private function reportedAt(object $event): ?\DateTimeImmutable
    {
        $at = is_string($event->create_time ?? null) ? date_create_immutable($event->create_time) : false;

        return $at ?: null;
    }

    private function recordPayment(string $type, object $resource, ?\DateTimeInterface $reportedAt): void
    {
        if ($type === 'PAYMENT.SALE.COMPLETED') {
            // A recurring charge: the sale carries the subscription id.
            $this->subscriptions->record(
                'paypal',
                $resource->billing_agreement_id ?? null,
                SubscriptionWebhookActions::PAID,
                $reportedAt
            );
            return;
        }

        if (isset(self::SUBSCRIPTION_OUTCOMES[$type])) {
            $this->subscriptions->record('paypal', $resource->id ?? null, self::SUBSCRIPTION_OUTCOMES[$type], $reportedAt);
        }
    }

    private function cancelSubscription(object $resource)
    {
        $this->subscriptions->cancel('paypal', $resource->id ?? null);
    }
}
