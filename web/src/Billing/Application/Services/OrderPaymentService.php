<?php

declare(strict_types=1);

namespace Billing\Application\Services;

use Billing\Application\Commands\CancelSubscriptionCommand;
use Billing\Application\Commands\FulfillOrderCommand;
use Billing\Application\Commands\PayOrderCommand;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Services\WorkspaceCreditLedger;
use Billing\Domain\ValueObjects\OrderStatus;
use Billing\Domain\ValueObjects\PaymentGateway;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\OfflinePaymentGatewayInterface;
use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Billing\Infrastructure\Payments\PurchaseToken;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Psr\Http\Message\UriInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Audit\SecurityAuditTrail;

/**
 * Coordinates payment proof and fulfillment under a database write lock.
 *
 * Provider callbacks and administrative offline approval deliberately share
 * this service so that there is a single paid-only, exactly-once transition.
 */
final class OrderPaymentService
{
    private WorkspaceCreditLedger $ledger;

    private OrderPaymentTransaction $transaction;

    public function __construct(
        private Dispatcher $dispatcher,
        private PaymentGatewayFactoryInterface $factory,
        EntityManagerInterface $em,
        #[Inject('config.security.offline_payments_enabled')]
        private bool $offlinePaymentsEnabled = false,
        ?SecurityAuditTrail $audit = null,
    ) {
        // Credits granted by the fulfilment change the workspace balance:
        // they go through the credit ledger, under the row lock (C2-31).
        $this->ledger = new WorkspaceCreditLedger($em);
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
        if ($gateway instanceof OfflinePaymentGatewayInterface) {
            throw new PaymentException(
                'Offline payments cannot be completed by a public callback'
            );
        }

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

    /**
     * Approve a pending offline order from the authenticated admin surface.
     */
    public function approveOfflinePayment(
        string $orderId,
        string $paymentReference,
        ?string $actorId = null,
    ): OrderEntity {
        if (!$this->offlinePaymentsEnabled) {
            throw new PaymentException('Offline payments are disabled');
        }

        $paymentReference = trim($paymentReference);
        if (
            strlen($paymentReference) < 3
            || strlen($paymentReference) > 255
        ) {
            throw new PaymentException('A valid payment reference is required');
        }

        return $this->transaction->withLockedOrder(
            $orderId,
            function (OrderEntity $order) use ($paymentReference): void {
                $this->approveOfflineOrder($order, $paymentReference);
            },
            'billing.offline_approval',
            'admin',
            $actorId,
            ['channel' => 'admin'],
        );
    }

    private function approveOfflineOrder(
        OrderEntity $order,
        string $paymentReference,
    ): void {
        $boundGateway = $order->getPaymentGateway()->value;
        if ($boundGateway === null || $boundGateway === '') {
            throw new PaymentException('Order has no bound payment gateway');
        }

        $gateway = $this->factory->createAvailableForPlan(
            $boundGateway,
            $order->getPlan()
        );
        if (!$gateway instanceof OfflinePaymentGatewayInterface) {
            throw new PaymentException(
                'Only offline orders can be approved administratively'
            );
        }

        if ($order->isPaid()) {
            if ($order->getExternalId()->value !== $paymentReference) {
                throw new PaymentException(
                    'Payment reference does not match the approved order'
                );
            }

            if (!$order->isFulfilled()) {
                $this->fulfillAndReplaceSubscription($order);
            }

            return;
        }

        if ($order->getStatus() !== OrderStatus::PENDING) {
            throw new PaymentException('Order is not awaiting payment');
        }

        $this->dispatcher->dispatch(new PayOrderCommand(
            $order,
            $boundGateway,
            $paymentReference
        ));
        $this->fulfillAndReplaceSubscription($order);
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

        if (
            $previousSubscription
            && $order->getPlan()->getBillingCycle()->isRenewable()
        ) {
            $this->dispatcher->dispatch(
                new CancelSubscriptionCommand($previousSubscription)
            );
        }

        $this->ledger->apply($workspace, function () use ($order): void {
            $this->dispatcher->dispatch(new FulfillOrderCommand($order));
        });
    }
}
