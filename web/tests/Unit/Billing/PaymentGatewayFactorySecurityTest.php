<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Billing\Infrastructure\Payments\Exceptions\GatewayNotFoundException;
use Billing\Infrastructure\Payments\Gateways\ManualPayment\ManualPayment;
use Billing\Infrastructure\Payments\PaymentGatewayFactory;
use Billing\Infrastructure\Payments\PaymentGatewayInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class PaymentGatewayFactorySecurityTest extends TestCase
{
    public function testDisabledGatewayIsRejectedForCheckout(): void
    {
        $gateway = new ManualPayment(false, 'one-time');
        $factory = $this->factory(true)
            ->register(ManualPayment::LOOKUP_KEY, $gateway);

        $this->expectException(GatewayNotFoundException::class);
        $factory->createAvailableForPlan(
            ManualPayment::LOOKUP_KEY,
            $this->plan(BillingCycle::ONE_TIME)
        );
    }

    public function testOfflineGatewayIsFailClosedBySecurityFlag(): void
    {
        $gateway = new ManualPayment(true, 'one-time');
        $factory = $this->factory(false)
            ->register(ManualPayment::LOOKUP_KEY, $gateway);

        $this->expectException(GatewayNotFoundException::class);
        $factory->createAvailableForPlan(
            ManualPayment::LOOKUP_KEY,
            $this->plan(BillingCycle::ONE_TIME)
        );
    }

    public function testPlanIncompatibleGatewayIsRejected(): void
    {
        $gateway = new ManualPayment(true, 'one-time');
        $factory = $this->factory(true)
            ->register(ManualPayment::LOOKUP_KEY, $gateway);

        $this->expectException(GatewayNotFoundException::class);
        $factory->createAvailableForPlan(
            ManualPayment::LOOKUP_KEY,
            $this->plan(BillingCycle::MONTHLY)
        );
    }

    public function testEnabledCompatibleGatewayIsReturned(): void
    {
        $gateway = new ManualPayment(true, 'one-time');
        $factory = $this->factory(true)
            ->register(ManualPayment::LOOKUP_KEY, $gateway);

        self::assertSame(
            $gateway,
            $factory->createAvailableForPlan(
                ManualPayment::LOOKUP_KEY,
                $this->plan(BillingCycle::ONE_TIME)
            )
        );
    }

    public function testCardAliasIsPersistedAsCanonicalProviderKey(): void
    {
        $gateway = $this->createStub(PaymentGatewayInterface::class);
        $gateway->method('isEnabled')->willReturn(true);
        $factory = $this->factory(false, 'provider-card')
            ->register('provider-card', $gateway);

        self::assertSame(
            'provider-card',
            $factory->canonicalKey('card')
        );
        self::assertSame(
            $gateway,
            $factory->createAvailableForPlan(
                'card',
                $this->plan(BillingCycle::ONE_TIME)
            )
        );
    }

    private function factory(
        bool $offlineEnabled,
        string $cardGateway = 'stripe',
    ): PaymentGatewayFactory {
        return new PaymentGatewayFactory(
            $this->createStub(ContainerInterface::class),
            $cardGateway,
            $offlineEnabled
        );
    }

    private function plan(BillingCycle $cycle): PlanEntity
    {
        return new PlanEntity(
            new Title('Audit plan'),
            new Price(1000),
            $cycle
        );
    }
}
