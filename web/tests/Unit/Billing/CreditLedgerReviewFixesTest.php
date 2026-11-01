<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Application\CommandHandlers\RenewSubscriptionCommandHandler;
use Billing\Application\Commands\RenewSubscriptionCommand;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Repositories\SubscriptionRepositoryInterface;
use Billing\Domain\Services\WorkspaceCreditLedger;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\ValueObjects\ExternalId;
use Billing\Domain\ValueObjects\PaymentGateway;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use DateTime;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionProperty;
use Shared\Domain\ValueObjects\CurrencyCode;
use Tests\Support\Fixtures;

/** Corrections apportées au verrou des crédits de Levi après la relecture du 15/10. */
final class CreditLedgerReviewFixesTest extends TestCase
{
    /** @var list<array{string,mixed}> */
    private array $remembered = [];
    private int $rollbacks = 0;
    private int $commits = 0;

    /** Critique : une échéance pas encore due fermait la connexion et bloquait les renouvellements suivants. */
    public function testASubscriptionNotYetDueNoLongerStopsTheNextRenewals(): void
    {
        $em = $this->entityManager();
        $em->expects(self::never())->method('close');
        $handler = new RenewSubscriptionCommandHandler(
            $this->createStub(SubscriptionRepositoryInterface::class),
            $this->createStub(EventDispatcherInterface::class),
            new WorkspaceCreditLedger($em),
        );
        $notDue = $this->subscription('+5 days');
        $due = $this->subscription('-1 day');
        $due->deductCredit(new CreditCount(40));

        $handler->handle(new RenewSubscriptionCommand($notDue));
        $handler->handle(new RenewSubscriptionCommand($due));

        self::assertSame(1, $this->rollbacks, 'The refusal is rolled back.');
        self::assertSame(1, $this->commits, 'The next subscription is still renewed.');
        self::assertSame(0.0, (float) $due->getUsageCount()->value);
    }

    /** Haute : le solde relu sous verrou n'était pas connu de Doctrine, des crédits restaient bloqués. */
    public function testTheBalancesReadUnderTheLockBecomeWhatDoctrineKnowsOfTheRow(): void
    {
        $subscription = $this->subscription('-1 day');
        (new WorkspaceCreditLedger($this->entityManager(allocated: 30.0)))->apply(
            $subscription->getWorkspace(),
            static fn () => null,
        );

        // Les crédits sont des décimaux : Doctrine les tient en texte, comme lus en base.
        self::assertContains(['allocated.value', '30'], $this->remembered);
        self::assertContains(['usageCount.value', '0'], $this->remembered);
    }

    /** Haute : un « impayé » ancien arrivé après le « payé » l'emportait. */
    public function testALatePaymentReportOlderThanTheLastOneIsIgnored(): void
    {
        $subscription = $this->subscription('-1 day');

        $subscription->recordPayment(new DateTimeImmutable('2026-10-15 10:00:05'));
        $subscription->recordPaymentFailure(new DateTimeImmutable('2026-10-15 10:00:00'));

        self::assertFalse($subscription->isUnpaid());

        $subscription->recordPaymentFailure(new DateTimeImmutable('2026-10-16 10:00:00'));
        self::assertTrue($subscription->isUnpaid());
    }

    private function entityManager(float $allocated = 0.0): EntityManagerInterface
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('beginTransaction')->willReturnCallback(fn () => true);
        $connection->method('commit')->willReturnCallback(function (): bool { $this->commits++; return true; });
        $connection->method('rollBack')->willReturnCallback(function (): bool { $this->rollbacks++; return true; });
        $connection->method('fetchAssociative')->willReturn([
            'credit_count' => 0, 'allocated_credit_count' => $allocated,
            'usage_session_credit_count' => 0, 'usage_session_resets_at' => null,
        ]);
        $connection->method('fetchOne')->willReturn(0);

        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('isScheduledForInsert')->willReturn(false);
        $unitOfWork->method('setOriginalEntityProperty')->willReturnCallback(
            function (int $oid, string $field, mixed $value): void { $this->remembered[] = [$field, $value]; }
        );

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('contains')->willReturn(true);
        $em->method('isOpen')->willReturn(true);
        $em->method('getConnection')->willReturn($connection);
        $em->method('getUnitOfWork')->willReturn($unitOfWork);

        return $em;
    }

    private function subscription(string $renewAt): SubscriptionEntity
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $plan = new PlanEntity(new Title('Ledger fixture'), new Price(1000), BillingCycle::MONTHLY);
        $plan->setCreditCount(new CreditCount(100));
        $order = new OrderEntity($workspace, $plan, CurrencyCode::USD);
        $order->initiatePayment(new PaymentGateway('provider'));
        $order->pay(new PaymentGateway('provider'), new ExternalId('provider-subscription-' . spl_object_id($plan)));
        $subscription = SubscriptionEntity::createFromOrder($order);
        $workspace->subscribe($subscription);
        $order->fulfill();
        (new ReflectionProperty(SubscriptionEntity::class, 'renewAt'))->setValue($subscription, new DateTime($renewAt));

        return $subscription;
    }
}
