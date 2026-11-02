<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments;

use Billing\Domain\Entities\AbstractPlanSuperclass;
use Billing\Infrastructure\Payments\Exceptions\GatewayNotFoundException;
use Override;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use RuntimeException;
use Traversable;

class PaymentGatewayFactory implements PaymentGatewayFactoryInterface
{
    /** @var array<string,class-string<PaymentGatewayInterface>|PaymentGatewayInterface> */
    private array $gateways = [];

    public function __construct(
        private ContainerInterface $container,
    ) {
    }

    /**
     * @return Traversable<string,PaymentGatewayInterface>
     * @throws NotFoundExceptionInterface
     * @throws ContainerExceptionInterface
     */
    public function getIterator(): Traversable
    {
        foreach ($this->gateways as $key => $gateway) {
            yield $key => $this->create($key);
        }
    }

    /**
     * @inheritDoc
     * @throws NotFoundExceptionInterface
     * @throws ContainerExceptionInterface
     */
    public function create(string $key): PaymentGatewayInterface
    {
        if (!isset($this->gateways[$key])) {
            throw new GatewayNotFoundException($key);
        }

        $gateway = $this->gateways[$key];

        if ($gateway instanceof PaymentGatewayInterface) {
            return $gateway;
        }

        $gateway = $this->resolveGateway($gateway);
        $this->gateways[$key] = $gateway;

        return $gateway;
    }

    #[Override]
    public function createAvailableForPlan(
        string $gateway,
        AbstractPlanSuperclass $plan
    ): PaymentGatewayInterface {
        $resolved = $this->create($gateway);

        if (!$resolved->isEnabled()) {
            throw new GatewayNotFoundException($gateway);
        }

        if (
            $resolved instanceof PlanAwarePaymentGatewayInterface
            && !$resolved->supportsPlan($plan)
        ) {
            throw new GatewayNotFoundException($gateway);
        }

        return $resolved;
    }

    #[Override]
    public function canonicalKey(string $gateway): string
    {
        return $gateway;
    }

    #[Override]
    public function register(
        string $key,
        string|PaymentGatewayInterface $gateway
    ): static {
        $this->gateways[$key] = $gateway;

        return $this;
    }

    /**
     * @param string $gateway
     * @return PaymentGatewayInterface
     * @throws NotFoundExceptionInterface
     * @throws ContainerExceptionInterface
     * @throws RuntimeException
     */
    private function resolveGateway(string $gateway): PaymentGatewayInterface
    {
        if (is_string($gateway)) {
            $gateway = $this->container->get($gateway);
        }

        if (!($gateway instanceof PaymentGatewayInterface)) {
            throw new \RuntimeException(
                "Gateway {$gateway} is not an instance of "
                    . PaymentGatewayInterface::class
            );
        }

        return $gateway;
    }
}
