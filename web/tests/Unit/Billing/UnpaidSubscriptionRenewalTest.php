<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Application\CommandHandlers\RecordSubscriptionPaymentCommandHandler;
use Billing\Application\CommandHandlers\RenewSubscriptionCommandHandler;
use Billing\Application\Commands\RecordSubscriptionPaymentCommand;
use Billing\Application\Commands\RenewSubscriptionCommand;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Events\SubscriptionUsageResetEvent;
use Billing\Domain\Exceptions\UnpaidSubscriptionException;
use Billing\Domain\Repositories\SubscriptionRepositoryInterface;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\ValueObjects\ExternalId;
use Billing\Domain\ValueObjects\PaymentGateway;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\SubscriptionPaymentOutcome;
use Billing\Domain\ValueObjects\Title;
use DateTime;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionProperty;
use Shared\Domain\ValueObjects\CurrencyCode;
use Tests\Support\Fixtures;

/**
 * C2-30: a subscription whose charge failed earns no credits until the
 * provider reports a payment. Before this correction, renew() reset the
 * usage every 30 days whatever the payment state.
 */
final class UnpaidSubscriptionRenewalTest extends TestCase
{
    public function testADueSubscriptionWithAFailedChargeIsNotRenewed(): void
    {
        $subscription = $this->dueSubscription(daysAgo: 1);
        $subscription->deductCredit(new CreditCount(40));
        $renewAt = $subscription->getRenewAt()?->format(DATE_ATOM);

        $subscription->recordPaymentFailure();

        try {
            $subscription->renew();
            self::fail('An unpaid subscription received its credits.');
        } catch (UnpaidSubscriptionException $exception) {
            self::assertSame($subscription, $exception->subscription);
        }

        self::assertTrue($subscription->isUnpaid());
        self::assertSame(
            40.0,
            (float) $subscription->getUsageCount()->value,
            'The usage was reset although the period is unpaid.',
        );
        self::assertSame(
            $renewAt,
            $subscription->getRenewAt()?->format(DATE_ATOM),
            'The renewal date moved although nothing was renewed.',
        );
    }

    public function testTheRenewalResumesOnceTheProviderReportsAPayment(): void
    {
        $subscription = $this->dueSubscription(daysAgo: 1);
        $subscription->deductCredit(new CreditCount(40));
        $subscription->recordPaymentFailure();
        $subscription->recordPayment();

        $subscription->renew();

        self::assertFalse($subscription->isUnpaid());
        self::assertNull($subscription->getPaymentFailedAt());
        self::assertSame(0.0, (float) $subscription->getUsageCount()->value);
        self::assertGreaterThan(new DateTimeImmutable(), $subscription->getRenewAt());
    }

    public function testASecondFailureKeepsTheFirstFailureDate(): void
    {
        $subscription = $this->dueSubscription(daysAgo: 1);

        $subscription->recordPaymentFailure();
        $first = $subscription->getPaymentFailedAt();
        $subscription->recordPaymentFailure();

        self::assertSame($first, $subscription->getPaymentFailedAt());
    }

    public function testARenewalHeldBackForSeveralPeriodsCatchesUpInOneStep(): void
    {
        $subscription = $this->dueSubscription(daysAgo: 100);

        $subscription->renew();

        $renewAt = $subscription->getRenewAt();
        self::assertGreaterThan(new DateTimeImmutable(), $renewAt);
        self::assertLessThanOrEqual(new DateTimeImmutable('+30 days'), $renewAt);
    }

    public function testTheRenewalHandlerSkipsAnUnpaidSubscriptionWithoutAResetEvent(): void
    {
        $subscription = $this->dueSubscription(daysAgo: 1);
        $subscription->deductCredit(new CreditCount(40));
        $subscription->recordPaymentFailure();
        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::never())->method('dispatch');
        $handler = new RenewSubscriptionCommandHandler($this->repository(), $events);

        $handler->handle(new RenewSubscriptionCommand($subscription));

        self::assertSame(40.0, (float) $subscription->getUsageCount()->value);
    }

    public function testTheRenewalHandlerRenewsAPaidSubscriptionAndAnnouncesTheReset(): void
    {
        $subscription = $this->dueSubscription(daysAgo: 1);
        $subscription->deductCredit(new CreditCount(40));
        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(SubscriptionUsageResetEvent::class));
        $handler = new RenewSubscriptionCommandHandler($this->repository(), $events);

        $handler->handle(new RenewSubscriptionCommand($subscription));

        self::assertSame(0.0, (float) $subscription->getUsageCount()->value);
    }

    public function testTheOutcomeCommandRecordsAFailureThenAPayment(): void
    {
        $subscription = $this->dueSubscription(daysAgo: 1);
        $handler = new RecordSubscriptionPaymentCommandHandler($this->repository());

        $handler->handle(
            new RecordSubscriptionPaymentCommand($subscription, SubscriptionPaymentOutcome::FAILED),
        );
        self::assertTrue($subscription->isUnpaid());

        $handler->handle(
            new RecordSubscriptionPaymentCommand($subscription, SubscriptionPaymentOutcome::PAID),
        );
        self::assertFalse($subscription->isUnpaid());
    }

    public function testTheOutcomeCommandLoadsTheSubscriptionById(): void
    {
        $subscription = $this->dueSubscription(daysAgo: 1);
        $repository = $this->createMock(SubscriptionRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('ofId')
            ->with($subscription->getId())
            ->willReturn($subscription);
        $handler = new RecordSubscriptionPaymentCommandHandler($repository);

        $handler->handle(new RecordSubscriptionPaymentCommand(
            (string) $subscription->getId()->getValue(),
            SubscriptionPaymentOutcome::FAILED,
        ));

        self::assertTrue($subscription->isUnpaid());
    }

    private function repository(): SubscriptionRepositoryInterface
    {
        return $this->createStub(SubscriptionRepositoryInterface::class);
    }

    /** A paid monthly subscription of 100 credits whose renewal date is in the past. */
    private function dueSubscription(int $daysAgo): SubscriptionEntity
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $plan = new PlanEntity(
            new Title('Monthly renewal fixture'),
            new Price(1000),
            BillingCycle::MONTHLY,
        );
        $plan->setCreditCount(new CreditCount(100));
        $order = new OrderEntity($workspace, $plan, CurrencyCode::USD);
        $order->initiatePayment(new PaymentGateway('provider'));
        $order->pay(new PaymentGateway('provider'), new ExternalId('provider-subscription-1'));
        $subscription = SubscriptionEntity::createFromOrder($order);
        $workspace->subscribe($subscription);
        $order->fulfill();

        $renewAt = new ReflectionProperty(SubscriptionEntity::class, 'renewAt');
        $renewAt->setValue($subscription, new DateTime('-' . $daysAgo . ' days'));

        return $subscription;
    }
}
