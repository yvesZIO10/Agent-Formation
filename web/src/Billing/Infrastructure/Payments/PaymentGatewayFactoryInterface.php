<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments;

use Billing\Domain\Entities\AbstractPlanSuperclass;
use Billing\Infrastructure\Payments\Exceptions\GatewayNotFoundException;
use IteratorAggregate;

/**
 * @extends IteratorAggregate<string,PaymentGatewayInterface>
 */
interface PaymentGatewayFactoryInterface extends IteratorAggregate
{
    public const CARD_PAYMENT_GATEWAY_KEY = 'card';

    /**
     * Creates a payment gateway instance based on the given gateway name.
     *
     * @param string $gateway The name of the gateway.
     * @return PaymentGatewayInterface The created payment gateway instance.
     * @throws GatewayNotFoundException
     */
    public function create(string $gateway): PaymentGatewayInterface;

    /**
     * Resolve a gateway that is safe to use for a concrete checkout/order.
     *
     * Disabled gateways, plan-incompatible gateways and offline gateways held
     * behind the security kill switch are deliberately reported as missing so
     * callers cannot distinguish or invoke a configured-but-unavailable path.
     *
     * @throws GatewayNotFoundException
     */
    public function createAvailableForPlan(
        string $gateway,
        AbstractPlanSuperclass $plan
    ): PaymentGatewayInterface;

    /**
     * Return the stable gateway key persisted on orders. In particular, the
     * generic `card` UI alias is normalized to the configured card provider.
     */
    public function canonicalKey(string $gateway): string;

    /**
     * Registers a payment gateway implementation.
     *
     * @param string $key Unique key for the gateway
     * @param class-string<PaymentGatewayInterface>|PaymentGatewayInterface $gateway
     * The gateway implementation or its class name.
     * @return static
     */
    public function register(
        string $key,
        string|PaymentGatewayInterface $gateway
    ): static;
}
