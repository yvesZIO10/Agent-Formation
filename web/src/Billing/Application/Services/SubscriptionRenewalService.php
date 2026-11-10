<?php

declare(strict_types=1);

namespace Billing\Application\Services;

use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Repositories\OrderRepositoryInterface;
use Billing\Domain\Repositories\SubscriptionRepositoryInterface;
use Billing\Domain\ValueObjects\ExternalId;
use Billing\Domain\ValueObjects\PaymentGateway;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Paystack\Paystack;
use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Renews the cards by their authorization. The reference of each charge is
 * written before Paystack is called and stays until the charge has an outcome,
 * read from the verification API: a timeout, a crash or a webhook arriving
 * first cannot lead to a second charge, or to a period given twice.
 */
class SubscriptionRenewalService
{
    /** Ahead of the end of the period, so that a good card never loses a day. */
    public const LEAD = '+1 day';

    public const MAX_ATTEMPTS = 3;
    public const RETRY_AFTER = '-1 day';

    /** How long Paystack may not know a charge sent to it, before it counts as never received. */
    private const UNKNOWN_AFTER = '-1 hour';

    public function __construct(
        private Paystack $paystack,
        private SubscriptionRepositoryInterface $subscriptions,
        private OrderRepositoryInterface $orders,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
    }

    public function run(): void
    {
        $now = new DateTimeImmutable();
        $due = $this->subscriptions->dueForRenewal(
            $now->modify(self::LEAD),
            $now->modify(self::RETRY_AFTER),
            self::MAX_ATTEMPTS,
        );

        foreach ($due as $subscription) {
            try {
                $this->renew($subscription);
            } catch (PaymentException $error) {
                // Unknown outcome: the reference stays, the next run reads it.
                $this->logger->warning('Renewal left pending', [
                    'subscription_id' => (string) $subscription->getId(),
                    'reason' => $error->getMessage(),
                ]);
            }
        }
    }

    private function renew(SubscriptionEntity $subscription): void
    {
        $reference = $subscription->getRenewalReference();

        if ($reference === null) {
            $reference = $this->claim($subscription);
            if ($reference === null) {
                return;
            }
            $this->paystack->chargeAuthorization($subscription, $reference);
        }

        $this->settle($reference);
    }

    /** Commits the reference before any money moves. Only one process gets it. */
    private function claim(SubscriptionEntity $subscription): ?string
    {
        $attempt = $subscription->getRenewalAttempts() + 1;
        $reference = sprintf(
            'ren-%s-%d-%d',
            $subscription->getId(),
            $subscription->getPaidUntil()?->getTimestamp(),
            $attempt,
        );

        $claimed = $this->em->getConnection()->executeStatement(
            'UPDATE subscription SET renewal_reference = ?, renewal_attempts = ?, renewal_attempted_at = ?'
            . ' WHERE id = ? AND renewal_reference IS NULL AND renewal_attempts = ?',
            [$reference, $attempt, gmdate('Y-m-d H:i:s'), $subscription->getId()->getValue()->getBytes(), $attempt - 1],
            [
                ParameterType::STRING,
                ParameterType::INTEGER,
                ParameterType::STRING,
                ParameterType::BINARY,
                ParameterType::INTEGER,
            ],
        );

        if ($claimed !== 1) {
            return null;
        }

        $this->em->refresh($subscription);

        return $reference;
    }

    /**
     * Reads what became of a charge and applies it once. Called by the run and
     * by the webhook, in any order: a reference already settled is no longer
     * on any subscription.
     *
     * @throws PaymentException When Paystack cannot say.
     */
    public function settle(string $reference): void
    {
        $subscription = $this->subscriptions->ofRenewalReference($reference);
        if ($subscription === null) {
            return;
        }

        $transaction = $this->paystack->verify($reference);
        $status = $transaction->status ?? null;

        if ($status === 'success') {
            $this->paid($subscription, $reference, $transaction);
        } elseif (in_array($status, ['failed', 'abandoned', 'reversed'], true) || $this->isLost($subscription, $status)) {
            $this->failed($subscription, $reference);
        }

        // Anything else is in progress: the reference stays, the next run reads it again.
    }

    private function isLost(SubscriptionEntity $subscription, ?string $status): bool
    {
        return $status === null
            && $subscription->getRenewalAttemptedAt() < new DateTimeImmutable(self::UNKNOWN_AFTER);
    }

    private function paid(SubscriptionEntity $subscription, string $reference, object $transaction): void
    {
        try {
            $this->paystack->assertAmount($transaction, $reference, $this->paystack->renewalAmountOf($subscription));
        } catch (PaymentException $error) {
            $this->logger->critical('Renewal paid with the wrong amount', [
                'subscription_id' => (string) $subscription->getId(),
                'reference' => $reference,
            ]);
            $this->failed($subscription, $reference);

            return;
        }

        $this->locked($subscription, $reference, function () use ($subscription, $reference): void {
            // The seats charged are those of the next period: a decrease takes effect now.
            $this->orders->add(OrderEntity::forRenewal(
                $subscription,
                new PaymentGateway(Paystack::LOOKUP_KEY),
                new ExternalId($reference),
            ));
            $subscription->applyScheduledSeats();
            $subscription->extendPaidPeriod();
        });
    }

    private function failed(SubscriptionEntity $subscription, string $reference): void
    {
        $this->locked($subscription, $reference, $subscription->failRenewal(...));
    }

    /** @param callable():void $outcome Runs only if the reference is still in flight. */
    private function locked(SubscriptionEntity $subscription, string $reference, callable $outcome): void
    {
        $this->em->getConnection()->transactional(function () use ($subscription, $reference, $outcome): void {
            $this->em->refresh($subscription, LockMode::PESSIMISTIC_WRITE);
            if ($subscription->getRenewalReference() === $reference) {
                $outcome();
                $this->em->flush();
            }
        });
    }
}
