<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Application\CommandHandlers\CancelSubscriptionCommandHandler;
use Billing\Application\Commands\CancelSubscriptionCommand;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Repositories\SubscriptionRepositoryInterface;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\ExternalId;
use Billing\Domain\ValueObjects\PaymentGateway;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\SubscriptionStatus;
use Billing\Domain\ValueObjects\Title;
use Billing\Infrastructure\Payments\Exceptions\GatewayNotFoundException;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Billing\Infrastructure\Payments\PaymentGatewayInterface;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\CurrencyCode;
use Tests\Support\Fixtures;

final class CancelSubscriptionSafetyTest extends TestCase
{
    public function testProviderFailureLeavesLocalSubscriptionActive(): void
    {
        $subscription = $this->subscription();
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects(self::once())
            ->method('cancelSubscription')
            ->with('provider-subscription-1')
            ->willThrowException(new PaymentException('provider unavailable'));

        $handler = $this->handler($gateway);
        try {
            $handler->handle(new CancelSubscriptionCommand($subscription));
            self::fail('Provider cancellation failure was swallowed.');
        } catch (PaymentException $error) {
            self::assertSame('provider unavailable', $error->getMessage());
        }

        self::assertNull($subscription->getCanceledAt());
        self::assertNull($subscription->getEndedAt());
        self::assertSame(SubscriptionStatus::ACTIVE, $subscription->getStatus());
    }

    public function testMissingGatewayLeavesLocalSubscriptionActive(): void
    {
        $subscription = $this->subscription();
        $factory = $this->createMock(PaymentGatewayFactoryInterface::class);
        $factory->expects(self::once())
            ->method('create')
            ->with('provider')
            ->willThrowException(new GatewayNotFoundException('provider'));
        $handler = new CancelSubscriptionCommandHandler(
            $this->createStub(SubscriptionRepositoryInterface::class),
            $factory,
        );

        $this->expectException(GatewayNotFoundException::class);
        try {
            $handler->handle(new CancelSubscriptionCommand($subscription));
        } finally {
            self::assertNull($subscription->getCanceledAt());
            self::assertSame(
                SubscriptionStatus::ACTIVE,
                $subscription->getStatus()
            );
        }
    }

    public function testConfirmedCancellationCanBeReplayedLocally(): void
    {
        $subscription = $this->subscription();
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects(self::exactly(2))
            ->method('cancelSubscription')
            ->with('provider-subscription-1');
        $handler = $this->handler($gateway);

        $handler->handle(new CancelSubscriptionCommand($subscription));
        $cancelledAt = $subscription->getCanceledAt();
        $handler->handle(new CancelSubscriptionCommand($subscription));

        self::assertNotNull($cancelledAt);
        self::assertSame($cancelledAt, $subscription->getCanceledAt());
        self::assertSame(
            SubscriptionStatus::CANCELED,
            $subscription->getStatus()
        );
    }

    private function handler(
        PaymentGatewayInterface $gateway,
    ): CancelSubscriptionCommandHandler {
        $factory = $this->createMock(PaymentGatewayFactoryInterface::class);
        $factory->method('create')->with('provider')->willReturn($gateway);

        return new CancelSubscriptionCommandHandler(
            $this->createStub(SubscriptionRepositoryInterface::class),
            $factory,
        );
    }

    private function subscription(): SubscriptionEntity
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $order = new OrderEntity(
            $workspace,
            new PlanEntity(
                new Title('Monthly cancellation fixture'),
                new Price(1000),
                BillingCycle::MONTHLY,
            ),
            CurrencyCode::USD,
        );
        $order->initiatePayment(new PaymentGateway('provider'));
        $order->pay(
            new PaymentGateway('provider'),
            new ExternalId('provider-subscription-1'),
        );
        $subscription = SubscriptionEntity::createFromOrder($order);
        $workspace->subscribe($subscription);
        $order->fulfill();

        return $subscription;
    }
}
