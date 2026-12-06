<?php

declare(strict_types=1);

namespace Billing\Domain\Entities;

use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\ExternalId;
use Billing\Domain\ValueObjects\PaymentGateway;
use Billing\Domain\ValueObjects\SubscriptionStatus;
use Billing\Domain\ValueObjects\TrialPeriodDays;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'subscription')]
#[ORM\UniqueConstraint(columns: ['payment_gateway', 'external_id'])]
#[ORM\UniqueConstraint(name: 'UNIQ_SUBSCRIPTION_RENEWAL_REFERENCE', columns: ['renewal_reference'])]
#[ORM\HasLifecycleCallbacks]
class SubscriptionEntity implements WorkspaceScoped
{
    /**  A unique numeric identifier of the entity. */
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Embedded(class: TrialPeriodDays::class, columnPrefix: false)]
    private TrialPeriodDays $trialPeriodDays;

    #[ORM\Embedded(class: PaymentGateway::class, columnPrefix: false)]
    private PaymentGateway $paymentGateway;

    #[ORM\Embedded(class: ExternalId::class, columnPrefix: false)]
    private ExternalId $externalId;

    /** Creation date and time of the entity */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    /** The date and time when the entity was last modified. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    /** The date and time when the cancellation request received */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'canceled_at', nullable: true)]
    private ?DateTimeInterface $canceledAt = null;

    /** Cancel subscription at this datetime */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'cancel_at', nullable: true)]
    private ?DateTimeInterface $cancelAt = null;

    /** Datetime when the subscription is actually cancelled/ended */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'ended_at', nullable: true)]
    private ?DateTimeInterface $endedAt = null;

    /** When the next period is due. Null once cancelled. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'renew_at', nullable: true)]
    private ?DateTimeInterface $renewAt = null;

    /**
     * When a renewal last failed, until a payment succeeds (C2-30). Paid days
     * stay paid: what cuts the rights is {@see $paidUntil} passing.
     */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'payment_failed_at', nullable: true)]
    private ?DateTimeInterface $paymentFailedAt = null;

    /**
     * End of the period actually paid, moved only by a verified payment. The
     * rights are read from it at each use: no scheduled task has to run for
     * an unpaid period to end (criterion 12).
     */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'paid_until', nullable: true)]
    private ?DateTimeInterface $paidUntil = null;

    /** The value of paid_until the expiry reminder was last sent for. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'reminder_sent_for', nullable: true)]
    private ?DateTimeInterface $reminderSentFor = null;

    /** Encrypted reusable card authorization. Null: prepaid, no automatic renewal. */
    #[ORM\Column(type: Types::TEXT, name: 'payment_authorization', nullable: true)]
    private ?string $paymentAuthorization = null;

    /** The provider only charges an authorization with the e-mail that created it. */
    #[ORM\Column(type: Types::STRING, name: 'payment_authorization_email', nullable: true)]
    private ?string $paymentAuthorizationEmail = null;

    /** The renewal charge in flight: set before the provider is called, cleared by its outcome. */
    #[ORM\Column(type: Types::STRING, length: 100, name: 'renewal_reference', nullable: true)]
    private ?string $renewalReference = null;

    #[ORM\Column(type: Types::INTEGER, name: 'renewal_attempts', options: ['default' => 0])]
    private int $renewalAttempts = 0;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'renewal_attempted_at', nullable: true)]
    private ?DateTimeInterface $renewalAttemptedAt = null;

    /**
     * The seats bought, as Claude Team (décision du 10/11): one Creator seat
     * for the owner, each admin and creator, one Learner seat per learner.
     * Null: not bought by the seat (a grant of the back office), bounded by
     * the plan only.
     */
    #[ORM\Column(type: Types::INTEGER, name: 'creator_seats', nullable: true)]
    private ?int $creatorSeats = null;

    #[ORM\Column(type: Types::INTEGER, name: 'learner_seats', nullable: true)]
    private ?int $learnerSeats = null;

    /** A decrease waits for the renewal: the seats stay paid until then, nothing is refunded. */
    #[ORM\Column(type: Types::INTEGER, name: 'next_creator_seats', nullable: true)]
    private ?int $nextCreatorSeats = null;

    #[ORM\Column(type: Types::INTEGER, name: 'next_learner_seats', nullable: true)]
    private ?int $nextLearnerSeats = null;

    #[ORM\OneToOne(targetEntity: OrderEntity::class, inversedBy: 'subscription')]
    private ?OrderEntity $order = null;

    #[ORM\ManyToOne(targetEntity: PlanSnapshotEntity::class)]
    #[ORM\JoinColumn(nullable: false)]
    private PlanSnapshotEntity $plan;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class, inversedBy: 'subscriptions')]
    #[ORM\JoinColumn(nullable: false)]
    private WorkspaceEntity $workspace;

    public static function createFromOrder(OrderEntity $order): self
    {
        $subs = new self(
            $order->getWorkspace(),
            $order->getPlan(),
            $order->getTrialPeriodDays(),
        );
        $subs->associateOrder($order);

        return $subs;
    }

    public function associateOrder(OrderEntity $order): void
    {
        $this->order = $order;
        $this->creatorSeats = $order->getCreatorSeats();
        $this->learnerSeats = $order->getLearnerSeats();
        $this->externalId = $order->getExternalId();
        $this->paymentGateway = $order->getPaymentGateway();
        if ($order->isPaid()) {
            $this->cancelAt = null;
            $this->canceledAt = null;

            // A paid period follows any trial. A trial nobody paid for gives the trial alone.
            $days = $this->trialPeriodDays->value;
            if ($order->getExternalId()->value !== null || $order->getTotalPrice(true)->value === 0) {
                $days += $this->cycleDays();
            }
            $this->paidUntil = $this->daysAfter($this->createdAt, $days);
            $this->renewAt = $this->paidUntil;
            [$this->paymentAuthorization, $this->paymentAuthorizationEmail] = $order->takePaymentAuthorization();
        }

        $order->setSubscription($this);
    }

    public function __construct(
        WorkspaceEntity $workspace,
        PlanSnapshotEntity $plan,
        ?TrialPeriodDays $trialPeriodDays = null,
    ) {
        $this->id = new Id();
        $this->trialPeriodDays = $trialPeriodDays ?: new TrialPeriodDays(0);
        $this->paymentGateway = new PaymentGateway();
        $this->externalId = new ExternalId();
        $this->createdAt = new DateTimeImmutable();
        $this->plan = $plan;

        // Only a trial grants days here. A paid plan needs a payment or a
        // deliberate grant from the back office: see grantPeriod().
        $this->renewAt = $this->daysAfter($this->createdAt, $this->trialPeriodDays->value ?: 30);
        if ($this->trialPeriodDays->value > 0) {
            $this->paidUntil = $this->renewAt;
        }

        if ($this->trialPeriodDays->value > 0) {
            $this->cancel();
        }

        $this->workspace = $workspace;
        $workspace->addSubscription($this);
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getTrialPeriodDays(): TrialPeriodDays
    {
        return $this->trialPeriodDays;
    }

    public function getPaymentGateway(): PaymentGateway
    {
        return $this->paymentGateway;
    }

    public function getExternalId(): ExternalId
    {
        return $this->externalId;
    }

    /** @return DateTimeInterface  */
    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    /** @return null|DateTimeInterface  */
    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function getCanceledAt(): ?DateTimeInterface
    {
        return $this->canceledAt;
    }

    public function getCancelAt(): ?DateTimeInterface
    {
        return $this->cancelAt;
    }

    public function getEndedAt(): ?DateTimeInterface
    {
        return $this->endedAt;
    }

    public function getRenewAt(): ?DateTimeInterface
    {
        return $this->renewAt;
    }

    public function getPaymentFailedAt(): ?DateTimeInterface
    {
        return $this->paymentFailedAt;
    }

    public function recordPaymentFailure(): void
    {
        $this->paymentFailedAt ??= new DateTime();
    }

    public function isUnpaid(): bool
    {
        return $this->paymentFailedAt !== null;
    }

    /** The next charge: none on a free plan or once cancelled. */
    public function getNextBillingAt(): ?DateTimeInterface
    {
        if ($this->endedAt || $this->canceledAt || $this->plan->getPrice()->value === 0) {
            return null;
        }

        return $this->paidUntil;
    }

    public function getPaidUntil(): ?DateTimeInterface
    {
        return $this->paidUntil;
    }

    /**
     * Whether the workspace may use what its plan gives, right now. The only
     * reading of the rights: nothing else decides it.
     */
    public function isEntitled(?DateTimeInterface $at = null): bool
    {
        $at ??= new DateTime();

        if ($this->endedAt !== null || ($this->cancelAt !== null && $this->cancelAt <= $at)) {
            return false;
        }

        return $this->plan->getPrice()->value === 0
            || ($this->paidUntil !== null && $this->paidUntil > $at);
    }

    /**
     * End of the current 30-day usage window, counted from the creation of
     * the subscription. Computed, so that minutes reset without a scheduled
     * task, on monthly and yearly plans alike.
     */
    public function usageWindowEnd(?DateTimeInterface $at = null): DateTimeImmutable
    {
        $length = 30 * 86400;
        $start = $this->createdAt->getTimestamp();
        $elapsed = max(0, ($at ?? new DateTime())->getTimestamp() - $start);

        return new DateTimeImmutable('@' . ($start + (intdiv($elapsed, $length) + 1) * $length));
    }

    /** The seats of a type bought. Null: not bought by the seat. */
    public function seatsOf(bool $creator): ?int
    {
        return $creator ? $this->creatorSeats : $this->learnerSeats;
    }

    /** The seats of a type from the next renewal on: a decrease waiting, or the same. */
    public function nextSeatsOf(bool $creator): ?int
    {
        return ($creator ? $this->nextCreatorSeats : $this->nextLearnerSeats) ?? $this->seatsOf($creator);
    }

    public function isBoughtBySeat(): bool
    {
        return $this->creatorSeats !== null;
    }

    /** Seats paid for the rest of the period: usable at once. */
    public function addSeats(int $creators, int $learners): void
    {
        $this->creatorSeats = (int) $this->creatorSeats + $creators;
        $this->learnerSeats = (int) $this->learnerSeats + $learners;
        // Buying back what a decrease was to remove keeps it.
        $this->nextCreatorSeats = $this->nextCreatorSeats === null ? null : max($this->nextCreatorSeats + $creators, 1);
        $this->nextLearnerSeats = $this->nextLearnerSeats === null ? null : $this->nextLearnerSeats + $learners;
    }

    /** A decrease, for the next renewal. Null keeps the seats of that type. */
    public function scheduleSeats(?int $creators, ?int $learners): void
    {
        $this->nextCreatorSeats = $creators === null || $creators === $this->creatorSeats ? null : $creators;
        $this->nextLearnerSeats = $learners === null || $learners === $this->learnerSeats ? null : $learners;
    }

    /** At the renewal, the decreases take effect. */
    public function applyScheduledSeats(): void
    {
        $this->creatorSeats = $this->nextSeatsOf(true);
        $this->learnerSeats = $this->nextSeatsOf(false);
        $this->nextCreatorSeats = null;
        $this->nextLearnerSeats = null;
    }

    /**
     * What one more seat costs until the end of the paid period, rounded up
     * to the franc, as Claude Team prorates a seat added during a cycle.
     */
    public function prorataOf(int $seatPrice, ?DateTimeInterface $at = null): int
    {
        $now = ($at ?? new DateTime())->getTimestamp();
        $end = $this->paidUntil?->getTimestamp() ?? $now;
        $left = max(0, $end - $now);

        return (int) ceil($seatPrice * min($left, $this->cycleDays() * 86400) / ($this->cycleDays() * 86400));
    }

    /** One period given by the back office, with no payment behind it. */
    public function grantPeriod(): void
    {
        $this->extendPaidPeriod();
    }

    /** A verified payment: one more period, after what is already paid. */
    public function extendPaidPeriod(): void
    {
        $now = new DateTime();
        $from = $this->paidUntil !== null && $this->paidUntil > $now ? $this->paidUntil : $now;

        $this->paidUntil = $this->daysAfter($from, $this->cycleDays());
        if ($this->canceledAt === null) {
            $this->renewAt = $this->paidUntil;
        } else {
            $this->cancelAt = $this->paidUntil;
        }

        $this->paymentFailedAt = null;
        $this->renewalReference = null;
        $this->renewalAttempts = 0;
        $this->reminderSentFor = null;
    }

    /** Pays for the same plan before the end: the days left are not lost. */
    public function continueAfter(self $previous): void
    {
        $this->paidUntil = $previous->paidUntil;
        // Paying early a period of seats added meanwhile: they stay.
        if ($previous->creatorSeats !== null && $this->creatorSeats !== null) {
            $this->creatorSeats = max($this->creatorSeats, $previous->creatorSeats);
            $this->learnerSeats = max((int) $this->learnerSeats, (int) $previous->learnerSeats);
        }
        $this->extendPaidPeriod();
    }

    public function getPaymentAuthorization(): ?string
    {
        return $this->paymentAuthorization;
    }

    public function getPaymentAuthorizationEmail(): ?string
    {
        return $this->paymentAuthorizationEmail;
    }

    public function getRenewalReference(): ?string
    {
        return $this->renewalReference;
    }

    public function getRenewalAttempts(): int
    {
        return $this->renewalAttempts;
    }

    public function getRenewalAttemptedAt(): ?DateTimeInterface
    {
        return $this->renewalAttemptedAt;
    }

    /** The charge in flight ended without a payment: the next attempt uses a new reference. */
    public function failRenewal(): void
    {
        $this->renewalReference = null;
        $this->recordPaymentFailure();
    }

    public function isExpiryReminderSent(): bool
    {
        return $this->reminderSentFor !== null
            && $this->reminderSentFor->getTimestamp() === $this->paidUntil?->getTimestamp();
    }

    public function markExpiryReminderSent(): void
    {
        $this->reminderSentFor = $this->paidUntil;
    }

    private function cycleDays(): int
    {
        return match ($this->plan->getBillingCycle()) {
            BillingCycle::MONTHLY => 30,
            BillingCycle::YEARLY => 365,
            BillingCycle::ONE_TIME => throw new DomainException('A pack of credits is no subscription.'),
        };
    }

    private function daysAfter(DateTimeInterface $from, int $days): DateTime
    {
        return (new DateTime($from->format('Y-m-d H:i:s')))->modify("+{$days} days");
    }

    public function getOrder(): ?OrderEntity
    {
        return $this->order;
    }

    public function getPlan(): PlanSnapshotEntity
    {
        return $this->plan;
    }

    public function getStatus(): SubscriptionStatus
    {
        if ($this->endedAt) {
            return SubscriptionStatus::ENDED;
        }

        if ($this->canceledAt) {
            return SubscriptionStatus::CANCELED;
        }

        if (!$this->isEntitled()) {
            return SubscriptionStatus::PAST_DUE;
        }

        if ($this->renewAt) {
            if (
                $this->trialPeriodDays->value > 0
                && $this->createdAt > new DateTime('-' . $this->trialPeriodDays->value . ' days')
            ) {
                return SubscriptionStatus::TRIALING;
            }

            return SubscriptionStatus::ACTIVE;
        }

        return SubscriptionStatus::UNKNOWN;
    }

    public function cancel(): void
    {
        if ($this->canceledAt) {
            return;
        }

        $this->canceledAt = new DateTime();

        // Resiliation: nothing can charge the card any more.
        $this->paymentAuthorization = null;
        $this->paymentAuthorizationEmail = null;

        if ($this->renewAt) {
            $this->cancelAt = $this->renewAt;
            $this->renewAt = null;

            return;
        }

        $this->cancelAt = new DateTime();
    }

    public function end(): void
    {
        $this->cancel();
        $this->endedAt = new DateTime();
    }

    public function isExpired(): bool
    {
        if (!$this->cancelAt) {
            return false;
        }

        return $this->cancelAt < new DateTime();
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }
}
