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
use Billing\Domain\Repositories\OrderRepositoryInterface;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\ValueObjects\OrderStatus;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Billing\Infrastructure\Payments\PaymentGatewayInterface;
use Billing\Infrastructure\Payments\PurchaseToken;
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
use Throwable;

final class CheckoutPaymentDurabilityTest extends TestCase
{
    public function testBindingCommitsBeforeProviderPurchase(): void
    {
        $order = $this->draftOrder();
        $events = [];
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects(self::once())
            ->method('purchase')
            ->with($order)
            ->willReturnCallback(
                static function (OrderEntity $order) use (&$events): PurchaseToken {
                    $events[] = 'purchase';
                    self::assertSame(OrderStatus::PENDING, $order->getStatus());
                    self::assertSame('online', $order->getPaymentGateway()->value);
                    self::assertSame(
                        ['transaction', 'flush', 'commit', 'purchase'],
                        $events
                    );

                    return new PurchaseToken('client-secret');
                }
            );
        $service = $this->service(
            $order,
            $gateway,
            $events,
            transactionCount: 1,
            refreshCount: 0,
            flushCount: 1,
        );

        $result = $service->startCheckoutPayment($order, 'online');

        self::assertInstanceOf(PurchaseToken::class, $result);
        self::assertSame(
            ['transaction', 'flush', 'commit', 'purchase'],
            $events
        );
    }

    public function testImmediateCallbackObservesCommittedOrder(): void
    {
        $order = $this->draftOrder();
        $events = [];
        $service = null;
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects(self::once())
            ->method('purchase')
            ->willReturnCallback(
                static function () use (
                    &$events,
                    &$service,
                    $order,
                ): PurchaseToken {
                    self::assertSame(
                        ['transaction', 'flush', 'commit'],
                        $events
                    );
                    self::assertSame(OrderStatus::PENDING, $order->getStatus());
                    self::assertInstanceOf(OrderPaymentService::class, $service);
                    $events[] = 'immediate-callback';
                    $service->completeOnlinePayment(
                        (string) $order->getId()->getValue(),
                        'online',
                        ['callback' => 'immediate'],
                    );

                    return new PurchaseToken('client-secret');
                }
            );
        $gateway->expects(self::once())
            ->method('completePurchase')
            ->with($order, ['callback' => 'immediate'])
            ->willReturn('charge-immediate');
        $service = $this->service(
            $order,
            $gateway,
            $events,
            transactionCount: 3,
            refreshCount: 2,
            flushCount: 3,
        );

        $service->startCheckoutPayment($order, 'online');

        self::assertSame(OrderStatus::COMPLETED, $order->getStatus());
        self::assertSame('charge-immediate', $order->getExternalId()->value);
        self::assertSame(3, count(array_keys($events, 'commit', true)));
    }

    public function testFlushFailurePreventsProviderEffectAndClearsState(): void
    {
        $order = $this->draftOrder();
        $events = [];
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects(self::never())->method('purchase');
        $service = $this->service(
            $order,
            $gateway,
            $events,
            transactionCount: 1,
            refreshCount: 0,
            flushCount: 1,
            clearCount: 1,
            flushFailure: new RuntimeException('synthetic flush failure'),
        );

        try {
            $service->startCheckoutPayment($order, 'online');
            self::fail('Provider was reached after a failed durability barrier.');
        } catch (RuntimeException $error) {
            self::assertSame('synthetic flush failure', $error->getMessage());
        }

        self::assertSame(['transaction', 'flush'], $events);
    }

    public function testProviderFailureLeavesCallbackRecoverableOrder(): void
    {
        $order = $this->draftOrder();
        $events = [];
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects(self::once())
            ->method('purchase')
            ->willReturnCallback(
                static function () use (&$events): never {
                    $events[] = 'provider-response-loss';
                    throw new PaymentException('synthetic provider response loss');
                }
            );
        $gateway->expects(self::once())
            ->method('completePurchase')
            ->willReturn('charge-recovered');
        $service = $this->service(
            $order,
            $gateway,
            $events,
            transactionCount: 3,
            refreshCount: 2,
            flushCount: 3,
        );

        try {
            $service->startCheckoutPayment($order, 'online');
            self::fail('Synthetic provider failure was ignored.');
        } catch (PaymentException $error) {
            self::assertSame(
                'synthetic provider response loss',
                $error->getMessage()
            );
        }

        self::assertSame(OrderStatus::PENDING, $order->getStatus());
        self::assertSame('online', $order->getPaymentGateway()->value);
        self::assertSame('commit', $events[2] ?? null);

        $service->completeOnlinePayment(
            (string) $order->getId()->getValue(),
            'online',
            ['callback' => 'delayed'],
        );

        self::assertSame(OrderStatus::COMPLETED, $order->getStatus());
        self::assertSame('charge-recovered', $order->getExternalId()->value);
    }

    public function testImmediateProofCommitsBeforeFulfillment(): void
    {
        $order = $this->draftOrder();
        $events = [];
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects(self::once())
            ->method('purchase')
            ->willReturn('charge-direct');
        $service = $this->service(
            $order,
            $gateway,
            $events,
            transactionCount: 3,
            refreshCount: 2,
            flushCount: 3,
        );

        $proof = $service->startCheckoutPayment($order, 'online');
        self::assertSame('charge-direct', $proof);
        self::assertSame(OrderStatus::PENDING, $order->getStatus());

        $service->completeStartedPayment(
            (string) $order->getId()->getValue(),
            $proof,
        );

        self::assertSame(OrderStatus::COMPLETED, $order->getStatus());
        self::assertSame('charge-direct', $order->getExternalId()->value);
        self::assertSame(3, count(array_keys($events, 'commit', true)));
    }

    public function testPaidCheckoutCommitsBeforeFulfillment(): void
    {
        $order = $this->draftOrder();
        $order->pay();
        $events = [];
        $service = $this->service(
            $order,
            $this->createStub(PaymentGatewayInterface::class),
            $events,
            transactionCount: 2,
            refreshCount: 1,
            flushCount: 2,
        );

        $service->completePaidCheckout($order);

        self::assertSame(OrderStatus::COMPLETED, $order->getStatus());
        self::assertSame(
            ['transaction', 'flush', 'commit'],
            array_slice($events, 0, 3)
        );
    }

    /**
     * @param list<string> $events
     */
    private function service(
        OrderEntity $order,
        PaymentGatewayInterface $gateway,
        array &$events,
        int $transactionCount,
        int $refreshCount,
        int $flushCount,
        int $clearCount = 0,
        ?Throwable $flushFailure = null,
    ): OrderPaymentService {
        $dispatcher = $this->createMock(Dispatcher::class);
        $fulfill = new FulfillOrderCommandHandler(
            $this->createStub(OrderRepositoryInterface::class),
            $this->createStub(EventDispatcherInterface::class)
        );
        $dispatcher->method('dispatch')->willReturnCallback(
            static function (object $command) use ($order, $fulfill): mixed {
                return match (true) {
                    $command instanceof ReadOrderCommand => $order,
                    $command instanceof PayOrderCommand => self::pay(
                        $order,
                        $command
                    ),
                    $command instanceof FulfillOrderCommand => $fulfill->handle(
                        $command
                    ),
                    $command instanceof CancelSubscriptionCommand => null,
                    default => throw new \LogicException(
                        'Unexpected command ' . $command::class
                    ),
                };
            }
        );

        $factory = $this->createMock(PaymentGatewayFactoryInterface::class);
        $factory->method('canonicalKey')->willReturn('online');
        $factory->method('createAvailableForPlan')->willReturn($gateway);

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly($transactionCount))
            ->method('transactional')
            ->willReturnCallback(
                static function (callable $operation) use (&$events): mixed {
                    $events[] = 'transaction';
                    $result = $operation();
                    $events[] = 'commit';

                    return $result;
                }
            );

        /** @var EntityManagerInterface&MockObject $entityManager */
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->expects(self::exactly($refreshCount))
            ->method('refresh')
            ->with($order, LockMode::PESSIMISTIC_WRITE);
        $flushAttempt = 0;
        $entityManager->expects(self::exactly($flushCount))
            ->method('flush')
            ->willReturnCallback(
                static function () use (
                    &$events,
                    &$flushAttempt,
                    $flushFailure,
                ): void {
                    $events[] = 'flush';
                    $flushAttempt++;
                    if ($flushAttempt === 1 && $flushFailure !== null) {
                        throw $flushFailure;
                    }
                }
            );
        $entityManager->expects(self::exactly($clearCount))->method('clear');

        return new OrderPaymentService(
            $dispatcher,
            $factory,
            $entityManager,
        );
    }

    private function draftOrder(): OrderEntity
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $plan = new PlanEntity(
            new Title('Durable checkout credits'),
            new Price(1000),
            BillingCycle::ONE_TIME,
        );
        $plan->setCreditCount(new CreditCount(50));

        return new OrderEntity(
            $workspace,
            $plan,
            CurrencyCode::USD,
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
