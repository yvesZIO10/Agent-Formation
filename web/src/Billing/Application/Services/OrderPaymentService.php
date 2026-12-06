<?php

declare(strict_types=1);

namespace Billing\Application\Services;

use Billing\Application\Commands\CancelSubscriptionCommand;
use Billing\Application\Commands\FulfillOrderCommand;
use Billing\Application\Commands\PayOrderCommand;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\ValueObjects\OrderStatus;
use Billing\Domain\ValueObjects\PaymentGateway;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Billing\Infrastructure\Payments\Paystack\Paystack;
use Billing\Infrastructure\Payments\PurchaseToken;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Http\Message\UriInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Audit\SecurityAuditTrail;

/**
 * Coordinates payment proof and fulfillment under a database write lock.
 *
 * Provider callbacks share this service so that there is a single paid-only,
 * exactly-once transition.
 */
final class OrderPaymentService
{
    private OrderPaymentTransaction $transaction;

    public function __construct(
        private Dispatcher $dispatcher,
        private PaymentGatewayFactoryInterface $factory,
        EntityManagerInterface $em,
        ?SecurityAuditTrail $audit = null,
    ) {
        $this->transaction = new OrderPaymentTransaction(
            $dispatcher,
            $em,
            $audit,
        );
    }

    /**
     * Persist the new order and its immutable gateway binding before the
     * provider can observe the callback URL or perform any external effect.
     */
    public function startCheckoutPayment(
        OrderEntity $order,
        string $requestedGateway,
    ): UriInterface|PurchaseToken|string {
        $gateway = $this->factory->createAvailableForPlan(
            $requestedGateway,
            $order->getPlan()
        );
        $gatewayKey = $this->factory->canonicalKey($requestedGateway);

        $this->transaction->commitCheckoutState(
            $order,
            static function (OrderEntity $order) use ($gatewayKey): void {
                $order->initiatePayment(new PaymentGateway($gatewayKey));
            }
        );

        return $gateway->purchase($order);
    }

    /**
     * Seats added during the period, charged at once on the card kept for the
     * renewals, as Claude Team. The order is bound before any money moves; its
     * outcome is read like any online payment, here or by the webhook later.
     *
     * @throws PaymentException When the outcome is unknown: the webhook settles it.
     */
    public function chargeKeptCard(OrderEntity $order, Paystack $paystack): OrderEntity
    {
        $subscription = $order->getWorkspace()->getSubscription()
            ?? throw new PaymentException('No subscription to add seats to');

        $this->transaction->commitCheckoutState(
            $order,
            static function (OrderEntity $order): void {
                $order->initiatePayment(new PaymentGateway(Paystack::LOOKUP_KEY));
            }
        );
        $paystack->chargeOrder($order, $subscription);

        return $this->completeOnlinePayment((string) $order->getId()->getValue(), Paystack::LOOKUP_KEY, []);
    }

    /**
     * An order during the period (seats or minutes added), paid at once as in
     * Claude Team: free, on the card kept for the renewals, or else on the
     * payment page, whose address comes back.
     */
    public function payDuringPeriod(OrderEntity $order, Paystack $paystack): OrderEntity|UriInterface
    {
        if ($order->getTotalPrice()->value === 0) {
            $order->pay();

            return $this->completePaidCheckout($order);
        }
        if ($order->getWorkspace()->getSubscription()?->getPaymentAuthorization() !== null) {
            return $this->chargeKeptCard($order, $paystack);
        }

        $answer = $this->startCheckoutPayment($order, Paystack::LOOKUP_KEY);
        if (!$answer instanceof UriInterface) {
            throw new PaymentException('The payment page did not open');
        }

        return $answer;
    }

    /**
     * Persist and fulfill an order that CreateOrderCommand already marked as
     * paid (for example, a zero-total or payment-free trial checkout).
     */
    public function completePaidCheckout(OrderEntity $order): OrderEntity
    {
        $this->transaction->commitCheckoutState(
            $order,
            static function (OrderEntity $order): void {
                if (!$order->isPaid()) {
                    throw new PaymentException('Checkout order is not paid');
                }
            }
        );

        return $this->resumePersistedFulfillment(
            (string) $order->getId()->getValue(),
            $order->getPaymentGateway()->value ?? 'none',
        );
    }

    /**
     * Record an immediate provider result after startCheckoutPayment() has
     * committed the order. The proof and fulfillment remain separate durable
     * transitions so either part can be retried safely.
     */
    public function completeStartedPayment(
        string $orderId,
        string $externalId,
    ): OrderEntity {
        $externalId = trim($externalId);
        if ($externalId === '' || strlen($externalId) > 255) {
            throw new PaymentException('Provider returned invalid payment proof');
        }

        $order = $this->transaction->withLockedOrder(
            $orderId,
            function (OrderEntity $order) use ($externalId): void {
                $this->recordStartedPayment($order, $externalId);
            },
            'billing.payment',
            'system',
            null,
            ['channel' => 'provider'],
        );

        if ($order->isFulfilled()) {
            return $order;
        }

        return $this->resumePersistedFulfillment(
            $orderId,
            $order->getPaymentGateway()->value ?? 'none',
        );
    }

    /**
     * Complete a provider-backed online payment.
     *
     * @param array<string,mixed> $params
     */
    public function completeOnlinePayment(
        string $orderId,
        string $requestedGateway,
        array $params,
    ): OrderEntity {
        $order = $this->transaction->withLockedOrder(
            $orderId,
            function (OrderEntity $order) use (
                $requestedGateway,
                $params,
            ): void {
                $this->verifyOnlinePayment(
                    $order,
                    $requestedGateway,
                    $params,
                );
            },
            'billing.payment',
            'system',
            null,
            [
                'channel' => 'provider',
                'gateway' => $requestedGateway,
            ],
        );

        if ($order->isFulfilled()) {
            return $order;
        }

        // Payment proof commits independently from fulfillment. If an event,
        // subscription replacement, or provider cancellation fails, a retry
        // observes PROCESSING and resumes here without repeating payment-side
        // effects (capture, trial refund, or subscription creation).
        return $this->resumePersistedFulfillment(
            $orderId,
            $requestedGateway,
        );
    }

    /** @param array<string,mixed> $params */
    private function verifyOnlinePayment(
        OrderEntity $order,
        string $requestedGateway,
        array $params,
    ): void {
        $canonicalGateway = $this->factory->canonicalKey($requestedGateway);
        $this->assertGatewayBinding($order, $canonicalGateway);

        // Completed and PROCESSING callbacks are resumable without repeating
        // capture, trial refund, or provider subscription creation.
        if (
            $order->isFulfilled()
            || $order->getStatus() === OrderStatus::PROCESSING
        ) {
            return;
        }
        if ($order->getStatus() !== OrderStatus::PENDING) {
            throw new PaymentException('Order is not awaiting payment');
        }

        $gateway = $this->factory->createAvailableForPlan(
            $requestedGateway,
            $order->getPlan()
        );
        $externalId = trim($gateway->completePurchase($order, $params));
        if ($externalId === '' || strlen($externalId) > 255) {
            throw new PaymentException('Provider returned invalid payment proof');
        }
        $this->dispatcher->dispatch(new PayOrderCommand(
            $order,
            $canonicalGateway,
            $externalId
        ));
    }

    private function resumeFulfillment(OrderEntity $order): void
    {
        if ($order->isFulfilled()) {
            return;
        }
        if ($order->getStatus() !== OrderStatus::PROCESSING) {
            throw new PaymentException('Order payment proof is unavailable');
        }
        $this->fulfillAndReplaceSubscription($order);
    }

    private function recordStartedPayment(
        OrderEntity $order,
        string $externalId,
    ): void {
        $boundGateway = $order->getPaymentGateway()->value;
        if ($boundGateway === null || $boundGateway === '') {
            throw new PaymentException('Order payment gateway is unavailable');
        }

        if ($order->isPaid()) {
            if ($order->getExternalId()->value !== $externalId) {
                throw new PaymentException('Provider payment proof does not match');
            }
            return;
        }

        if ($order->getStatus() !== OrderStatus::PENDING) {
            throw new PaymentException('Order is not awaiting payment');
        }

        $this->dispatcher->dispatch(new PayOrderCommand(
            $order,
            $boundGateway,
            $externalId,
        ));
    }

    private function resumePersistedFulfillment(
        string $orderId,
        string $gateway,
    ): OrderEntity {
        return $this->transaction->withLockedOrder(
            $orderId,
            function (OrderEntity $order): void {
                $this->resumeFulfillment($order);
            },
            'billing.fulfillment',
            'system',
            null,
            [
                'channel' => 'provider',
                'gateway' => $gateway,
            ],
        );
    }

    private function assertGatewayBinding(
        OrderEntity $order,
        string $callbackGateway,
    ): void {
        $boundGateway = $order->getPaymentGateway()->value;

        if (
            $boundGateway === null
            || $boundGateway === ''
            || $boundGateway !== $callbackGateway
        ) {
            throw new PaymentException(
                'Callback gateway does not match the order'
            );
        }
    }

    private function fulfillAndReplaceSubscription(OrderEntity $order): void
    {
        $workspace = $order->getWorkspace();
        $previousSubscription = $workspace->getSubscription();

        // Seats, minutes or credits added keep the subscription; a period replaces it.
        if ($previousSubscription && $order->getKind() === OrderEntity::SUBSCRIBE) {
            $this->dispatcher->dispatch(
                new CancelSubscriptionCommand($previousSubscription)
            );
        }

        $this->dispatcher->dispatch(new FulfillOrderCommand($order));
    }
}
