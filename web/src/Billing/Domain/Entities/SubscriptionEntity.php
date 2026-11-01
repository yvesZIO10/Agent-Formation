<?php

declare(strict_types=1);

namespace Billing\Domain\Entities;

use Billing\Domain\Exceptions\NotDueException;
use Billing\Domain\Exceptions\NotSubscriptionPlanException;
use Billing\Domain\Exceptions\UnpaidSubscriptionException;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\ValueObjects\ExternalId;
use Billing\Domain\ValueObjects\PaymentGateway;
use Billing\Domain\ValueObjects\SubscriptionStatus;
use Billing\Domain\ValueObjects\TrialPeriodDays;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'subscription')]
#[ORM\UniqueConstraint(columns: ['payment_gateway', 'external_id'])]
#[ORM\HasLifecycleCallbacks]
class SubscriptionEntity
{
    /**  A unique numeric identifier of the entity. */
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Embedded(class: TrialPeriodDays::class, columnPrefix: false)]
    private TrialPeriodDays $trialPeriodDays;

    #[ORM\Embedded(class: CreditCount::class, columnPrefix: 'usage_')]
    private CreditCount $usageCount;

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

    /**
     * The date and time to reset the credit usage next time.
     * For one time payments, this value is always null.
     *
     * For recurring payments, this value is set to the next current
     * reset_at plus 30 days.
     *
     * First reset date is set at the time of the activation to the
     * trials_period_days later (if trial_days > 0), otherwise it is set to the
     * current date plus 30 days .
     */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'renew_at', nullable: true)]
    private ?DateTimeInterface $renewAt = null;

    /**
     * When the payment provider last reported a failed charge, until it
     * reports a successful one (C2-30). While set, renew() gives no credit.
     */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'payment_failed_at', nullable: true)]
    private ?DateTimeInterface $paymentFailedAt = null;

    /**
     * When the provider issued the payment report applied last. Providers do
     * not deliver in order: a report older than this one is ignored, so a
     * late "failed" never undoes a newer "paid" (review of 15/10).
     */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'payment_status_at', nullable: true)]
    private ?DateTimeInterface $paymentStatusAt = null;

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
        $this->externalId = $order->getExternalId();
        $this->paymentGateway = $order->getPaymentGateway();
        if ($order->isPaid()) {
            $this->cancelAt = null;
            $this->canceledAt = null;

            $renewIn = $this->trialPeriodDays->value > 0
                ? $this->trialPeriodDays->value
                : 30;
            $this->renewAt = new DateTime(
                $this->createdAt->format('Y-m-d H:i:s')
                    . " +{$renewIn} days",
            );
        }

        $order->setSubscription($this);
    }

    /**
     * @throws NotSubscriptionPlanException
     */
    public function __construct(
        WorkspaceEntity $workspace,
        PlanSnapshotEntity $plan,
        ?TrialPeriodDays $trialPeriodDays = null,
    ) {
        if (!$plan->getBillingCycle()->isRenewable()) {
            throw new NotSubscriptionPlanException($plan);
        }

        $this->id = new Id();
        $this->trialPeriodDays = $trialPeriodDays ?: new TrialPeriodDays(0);
        $this->usageCount = new CreditCount(0);
        $this->paymentGateway = new PaymentGateway();
        $this->externalId = new ExternalId();
        $this->createdAt = new DateTimeImmutable();
        $this->plan = $plan;

        $renewIn = $this->trialPeriodDays->value > 0 ? $this->trialPeriodDays->value : 30;
        $this->renewAt = new DateTime(
            $this->createdAt->format('Y-m-d H:i:s') . " +{$renewIn} days"
        );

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

    public function getUsageCount(): CreditCount
    {
        return $this->usageCount;
    }

    /** Reserved to the credit ledger (C2-31): the value just read from the locked row. */
    public function reloadUsageCount(CreditCount $usageCount): void
    {
        $this->usageCount = $usageCount;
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

    /** The provider reported a failed charge: credit renewals stop until it reports a payment (C2-30). */
    public function recordPaymentFailure(?DateTimeInterface $reportedAt = null): void
    {
        if (!$this->acceptsReportFrom($reportedAt)) {
            return;
        }

        if ($this->paymentFailedAt === null) {
            $this->paymentFailedAt = new DateTime();
        }
    }

    /** The provider reported a successful charge: credit renewals resume (C2-30). */
    public function recordPayment(?DateTimeInterface $reportedAt = null): void
    {
        if (!$this->acceptsReportFrom($reportedAt)) {
            return;
        }

        $this->paymentFailedAt = null;
    }

    private function acceptsReportFrom(?DateTimeInterface $reportedAt): bool
    {
        if ($reportedAt !== null && $this->paymentStatusAt !== null && $reportedAt < $this->paymentStatusAt) {
            return false;
        }

        $this->paymentStatusAt = $reportedAt ?? new DateTime();

        return true;
    }

    public function isUnpaid(): bool
    {
        return $this->paymentFailedAt !== null;
    }

    /**
     * Next payment date derived from subscription start and plan billing cycle.
     * Usage resets ({@see getRenewAt()}) may occur more frequently (e.g. yearly
     * plans bill annually but usage resets every 30 days).
     */
    public function getNextBillingAt(): ?DateTimeInterface
    {
        if ($this->endedAt) {
            return null;
        }

        $plan = $this->plan;
        $cycle = $plan->getBillingCycle();

        if (!$cycle->isRecurring()) {
            return null;
        }

        if ((float) $plan->getPrice()->value <= 0) {
            return null;
        }

        if ($this->canceledAt && !$this->renewAt) {
            return null;
        }

        $intervalDays = match ($cycle) {
            BillingCycle::MONTHLY => 30,
            BillingCycle::YEARLY => 365,
            default => null,
        };

        if ($intervalDays === null) {
            return null;
        }

        $anchor = DateTimeImmutable::createFromInterface($this->createdAt);

        if (
            $this->trialPeriodDays->value > 0
            && $this->getStatus() === SubscriptionStatus::TRIALING
        ) {
            $trialEnds = $anchor->modify(
                '+' . $this->trialPeriodDays->value . ' days'
            );

            if ($trialEnds > new DateTimeImmutable()) {
                return $trialEnds;
            }

            $anchor = $trialEnds;
        }

        $now = new DateTimeImmutable();
        $next = $anchor;

        while ($next <= $now) {
            $next = $next->modify('+' . $intervalDays . ' days');
        }

        return $next;
    }

    public function getOrder(): ?OrderEntity
    {
        return $this->order;
    }

    public function getPlan(): PlanSnapshotEntity
    {
        return $this->plan;
    }

    /**
     * Get remaining credit
     *
     * @return CreditCount
     */
    public function getCredit(): CreditCount
    {
        $plan = $this->plan;

        if ($plan->getCreditCount()->value === null) {
            // Unlimited token credit
            return new CreditCount();
        }

        if ($this->usageCount->value === null) {
            // No usage yet
            return $plan->getCreditCount();
        }

        $credit = (float) $plan->getCreditCount()->value - (float) $this->usageCount->value;
        return new CreditCount($credit > 0 ? $credit : 0);
    }

    /**
     * Deduct credit from the subscription
     *
     * @param CreditCount $count
     * @return CreditCount The remaining credit after deduction
     */
    public function deductCredit(CreditCount $count): CreditCount
    {
        $credit = $this->getCredit();

        if ((float) $credit->value <= 0) {
            return $count;
        }

        if (
            $credit->value === null
            || (float)$credit->value > (float)$count->value
        ) {
            $this->usageCount = new CreditCount(
                (float) $this->usageCount->value + (float) $count->value
            );

            return new CreditCount(0);
        }

        $this->usageCount = new CreditCount(
            (float) $this->usageCount->value + (float) $credit->value
        );

        return new CreditCount((float) $count->value - (float) $credit->value);
    }

    public function getStatus(): SubscriptionStatus
    {
        if ($this->endedAt) {
            return SubscriptionStatus::ENDED;
        }

        if ($this->canceledAt) {
            return SubscriptionStatus::CANCELED;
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

    /**
     * @return SubscriptionEntity
     * @throws NotDueException
     * @throws UnpaidSubscriptionException
     */
    public function renew(): self
    {
        if (
            !$this->renewAt
            || $this->renewAt > new DateTime()
        ) {
            throw new NotDueException($this);
        }

        if ($this->paymentFailedAt !== null) {
            throw new UnpaidSubscriptionException($this);
        }

        $ws = $this->getWorkspace();
        $snapshot = $this->getPlan();

        // Reset usage count
        $this->usageCount = new CreditCount(0);

        // Close debt if any
        $balance = $ws->getCreditCount();
        if ($balance->value !== null && (float) $balance->value < 0) {
            $max = $snapshot->getCreditCount();
            $debt = abs((float) $balance->value);

            if ($debt <= (float) $max->value) {
                // We have enough credits to close the debt
                $this->usageCount = new CreditCount($debt);
            } else {
                // We don't have enough credits to close the debt
                // So we use the max credit
                $this->usageCount = $max;
            }

            // Deduct from debt
            $ws->addCredits($this->usageCount);
        }

        // Set next reset date. A renewal held back (unpaid period, cron
        // outage) catches up in one step: the usage is reset once, not once
        // per missed period.
        $now = new DateTime();
        $next = new DateTime($this->renewAt->format('Y-m-d H:i:s'));
        do {
            $next->modify('+30 days');
        } while ($next <= $now);
        $this->renewAt = $next;

        return $this;
    }
}
