<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Application\CommandHandlers\FulfillOrderCommandHandler;
use Billing\Application\Commands\CancelSubscriptionCommand;
use Billing\Application\Commands\FulfillOrderCommand;
use Billing\Application\Commands\PayOrderCommand;
use Billing\Application\Commands\ReadOrderCommand;
use Billing\Application\Services\OrderPaymentService;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Exceptions\InvalidOrderStateException;
use Billing\Domain\Exceptions\PaymentBindingMismatchException;
use Billing\Domain\Repositories\OrderRepositoryInterface;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\ValueObjects\ExternalId;
use Billing\Domain\ValueObjects\OrderStatus;
use Billing\Domain\ValueObjects\PaymentGateway;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Gateways\ManualPayment\ManualPayment;
use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Billing\Infrastructure\Payments\PaymentGatewayInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Shared\Domain\ValueObjects\CurrencyCode;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;

final class OrderPaymentStateMachineTest extends TestCase
{
    public function testValidOnlineCallbackFulfillsExactlyOnceOnReplay(): void
    {
        $order = $this->pendingOrder('online');
        $before = (float) $order->getWorkspace()->getCreditCount()->value;
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects(self::once())
            ->method('completePurchase')
            ->with($order, ['proof' => 'provider-proof'])
            ->willReturn('charge-123');

        $service = $this->service(
            $order,
            $gateway,
            'online',
            false,
            3
        );

        $service->completeOnlinePayment(
            (string) $order->getId()->getValue(),
            'online',
            ['proof' => 'provider-proof']
        );
        $service->completeOnlinePayment(
            (string) $order->getId()->getValue(),
            'online',
            ['proof' => 'provider-proof']
        );

        self::assertSame(OrderStatus::COMPLETED, $order->getStatus());
        self::assertSame('online', $order->getPaymentGateway()->value);
        self::assertSame('charge-123', $order->getExternalId()->value);
        self::assertSame(
            $before + 50.0,
            (float) $order->getWorkspace()->getCreditCount()->value
        );
    }

    public function testPaidProofResumesFulfillmentWithoutProviderReplay(): void
    {
        $order = $this->pendingOrder('online');
        $before = (float) $order->getWorkspace()->getCreditCount()->value;
        $firstGateway = $this->createMock(PaymentGatewayInterface::class);
        $firstGateway->expects(self::once())
            ->method('completePurchase')
            ->willReturn('charge-durable-before-fulfillment');
        $failing = $this->service(
            $order,
            $firstGateway,
            'online',
            false,
            2,
            1,
            true,
        );

        try {
            $failing->completeOnlinePayment(
                (string) $order->getId()->getValue(),
                'online',
                ['proof' => 'provider-proof'],
            );
            self::fail('Synthetic fulfillment failure was ignored.');
        } catch (RuntimeException $error) {
            self::assertSame(
                'synthetic fulfillment failure',
                $error->getMessage()
            );
        }

        self::assertSame(OrderStatus::PROCESSING, $order->getStatus());
        self::assertSame(
            'charge-durable-before-fulfillment',
            $order->getExternalId()->value
        );
        self::assertSame(
            $before,
            (float) $order->getWorkspace()->getCreditCount()->value
        );

        $retryGateway = $this->createMock(PaymentGatewayInterface::class);
        $retryGateway->expects(self::never())->method('completePurchase');
        $retry = $this->service(
            $order,
            $retryGateway,
            'online',
            false,
            2,
        );
        $retry->completeOnlinePayment(
            (string) $order->getId()->getValue(),
            'online',
            ['proof' => 'provider-proof'],
        );

        self::assertSame(OrderStatus::COMPLETED, $order->getStatus());
        self::assertSame(
            $before + 50.0,
            (float) $order->getWorkspace()->getCreditCount()->value
        );
    }

    public function testSubstitutedCallbackGatewayIsRejectedBeforeProviderCall(): void
    {
        $order = $this->pendingOrder('online');
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects(self::never())->method('completePurchase');
        $service = $this->service(
            $order,
            $gateway,
            'attacker-gateway',
            false,
            1,
            0
        );

        try {
            $service->completeOnlinePayment(
                (string) $order->getId()->getValue(),
                'attacker-gateway',
                []
            );
            self::fail('Gateway substitution must be rejected');
        } catch (PaymentException) {
            self::assertSame(OrderStatus::PENDING, $order->getStatus());
            self::assertFalse($order->isFulfilled());
        }
    }

    public function testOfflineGatewayCanNeverCompleteThroughPublicCallback(): void
    {
        $order = $this->pendingOrder(ManualPayment::LOOKUP_KEY);
        $gateway = new ManualPayment(true, 'one-time');
        $service = $this->service(
            $order,
            $gateway,
            ManualPayment::LOOKUP_KEY,
            true,
            1,
            0
        );

        $this->expectException(PaymentException::class);

        try {
            $service->completeOnlinePayment(
                (string) $order->getId()->getValue(),
                ManualPayment::LOOKUP_KEY,
                []
            );
        } finally {
            self::assertSame(OrderStatus::PENDING, $order->getStatus());
            self::assertFalse($order->isPaid());
        }
    }

    public function testOfflineApprovalRequiresKillSwitchAndPaymentEvidence(): void
    {
        $order = $this->pendingOrder(ManualPayment::LOOKUP_KEY);
        $gateway = new ManualPayment(true, 'one-time');
        $disabled = $this->service(
            $order,
            $gateway,
            ManualPayment::LOOKUP_KEY,
            false,
            0,
            0
        );

        try {
            $disabled->approveOfflinePayment(
                (string) $order->getId()->getValue(),
                'bank-ref-1'
            );
            self::fail('Disabled offline approval must fail');
        } catch (PaymentException) {
            self::assertSame(OrderStatus::PENDING, $order->getStatus());
        }

        $enabled = $this->service(
            $order,
            $gateway,
            ManualPayment::LOOKUP_KEY,
            true,
            0,
            0
        );

        foreach (['', '  ', 'x'] as $missingProof) {
            try {
                $enabled->approveOfflinePayment(
                    (string) $order->getId()->getValue(),
                    $missingProof
                );
                self::fail('Missing evidence must fail');
            } catch (PaymentException) {
                self::assertSame(OrderStatus::PENDING, $order->getStatus());
            }
        }
    }

    public function testOfflineAdminApprovalIsIdempotentAndReferenceBound(): void
    {
        $order = $this->pendingOrder(ManualPayment::LOOKUP_KEY);
        $before = (float) $order->getWorkspace()->getCreditCount()->value;
        $gateway = new ManualPayment(true, 'one-time');
        $service = $this->service(
            $order,
            $gateway,
            ManualPayment::LOOKUP_KEY,
            true,
            3,
            2
        );

        $service->approveOfflinePayment(
            (string) $order->getId()->getValue(),
            'bank-ref-1'
        );
        $service->approveOfflinePayment(
            (string) $order->getId()->getValue(),
            'bank-ref-1'
        );

        self::assertSame(OrderStatus::COMPLETED, $order->getStatus());
        self::assertSame('bank-ref-1', $order->getExternalId()->value);
        self::assertSame(
            $before + 50.0,
            (float) $order->getWorkspace()->getCreditCount()->value
        );

        $this->expectException(PaymentException::class);
        $service->approveOfflinePayment(
            (string) $order->getId()->getValue(),
            'different-reference'
        );
    }

    public function testCancelledOfflineOrderCannotBeApproved(): void
    {
        $order = $this->pendingOrder(ManualPayment::LOOKUP_KEY);
        $order->cancel();
        $service = $this->service(
            $order,
            new ManualPayment(true, 'one-time'),
            ManualPayment::LOOKUP_KEY,
            true,
            1,
            0
        );

        $this->expectException(PaymentException::class);
        $service->approveOfflinePayment(
            (string) $order->getId()->getValue(),
            'bank-ref-1'
        );
    }

    public function testUnpaidOrderCannotBeFulfilledDirectly(): void
    {
        $order = $this->pendingOrder(ManualPayment::LOOKUP_KEY);
        $handler = new FulfillOrderCommandHandler(
            $this->createStub(OrderRepositoryInterface::class),
            $this->createStub(EventDispatcherInterface::class)
        );

        $this->expectException(InvalidOrderStateException::class);
        $handler->handle(new FulfillOrderCommand($order));
    }

    public function testBoundGatewayCannotBeChangedWhilePaying(): void
    {
        $order = $this->pendingOrder('online');

        $this->expectException(PaymentBindingMismatchException::class);
        $order->pay(
            new PaymentGateway('substituted'),
            new ExternalId('charge-1')
        );
    }

    private function pendingOrder(string $gateway): OrderEntity
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $plan = new PlanEntity(
            new Title('One-time audit credits'),
            new Price(1000),
            BillingCycle::ONE_TIME
        );
        $plan->setCreditCount(new CreditCount(50));
        $order = new OrderEntity(
            $workspace,
            $plan,
            CurrencyCode::USD
        );
        $order->initiatePayment(new PaymentGateway($gateway));

        return $order;
    }

    private function service(
        OrderEntity $order,
        PaymentGatewayInterface $gateway,
        string $canonicalGateway,
        bool $offlineEnabled,
        int $transactionCount = 1,
        ?int $flushCount = null,
        bool $failFulfillment = false,
    ): OrderPaymentService {
        $dispatcher = $this->createMock(Dispatcher::class);
        $fulfill = new FulfillOrderCommandHandler(
            $this->createStub(OrderRepositoryInterface::class),
            $this->createStub(EventDispatcherInterface::class)
        );
        $dispatcher->method('dispatch')->willReturnCallback(
            static function (object $command) use (
                $order,
                $fulfill,
                $failFulfillment,
            ): mixed {
                return match (true) {
                    $command instanceof ReadOrderCommand => $order,
                    $command instanceof PayOrderCommand => self::pay(
                        $order,
                        $command
                    ),
                    $command instanceof FulfillOrderCommand => $failFulfillment
                        ? throw new RuntimeException(
                            'synthetic fulfillment failure'
                        )
                        : $fulfill->handle($command),
                    $command instanceof CancelSubscriptionCommand => null,
                    default => throw new \LogicException(
                        'Unexpected command ' . $command::class
                    ),
                };
            }
        );

        $factory = $this->createMock(PaymentGatewayFactoryInterface::class);
        $factory->method('canonicalKey')->willReturn($canonicalGateway);
        $factory->method('createAvailableForPlan')->willReturn($gateway);

        /** @var EntityManagerInterface&MockObject $em */
        $em = $this->createMock(EntityManagerInterface::class);
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly($transactionCount))
            ->method('transactional')
            ->willReturnCallback(
                static fn(callable $operation): mixed => $operation()
            );
        $em->method('getConnection')->willReturn($connection);
        $em->expects(self::exactly($transactionCount))
            ->method('refresh')
            ->with($order, LockMode::PESSIMISTIC_WRITE);
        $em->expects(self::exactly($flushCount ?? $transactionCount))
            ->method('flush');
        $em->expects(self::exactly(
            $transactionCount - ($flushCount ?? $transactionCount)
        ))->method('clear');

        return new OrderPaymentService(
            $dispatcher,
            $factory,
            $em,
            $offlineEnabled
        );
    }

    private static function pay(
        OrderEntity $order,
        PayOrderCommand $command,
    ): OrderEntity {
        $order->pay($command->gateway, $command->externalId);
        return $order;
    }
}
