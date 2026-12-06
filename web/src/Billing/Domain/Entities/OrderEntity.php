<?php

declare(strict_types=1);

namespace Billing\Domain\Entities;

use Billing\Domain\Exceptions\AlreadyFulfilledException;
use Billing\Domain\Exceptions\AlreadyPaidException;
use Billing\Domain\Exceptions\InvalidOrderStateException;
use Billing\Domain\Exceptions\PaymentBindingMismatchException;
use Billing\Domain\ValueObjects\ExternalId;
use Billing\Domain\ValueObjects\OrderStatus;
use Billing\Domain\ValueObjects\PaymentGateway;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\TaxAmount;
use Billing\Domain\ValueObjects\TaxLine;
use Billing\Domain\ValueObjects\TrialPeriodDays;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Shared\Domain\ValueObjects\CurrencyCode;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: '`order`')]
#[ORM\Index(columns: ['status'])]
#[ORM\UniqueConstraint(
    name: 'UNIQ_ORDER_PAYMENT_PROOF',
    columns: ['payment_gateway', 'external_id'],
)]
#[ORM\HasLifecycleCallbacks]
class OrderEntity implements WorkspaceScoped
{
    /** A unique numeric identifier of the entity. */
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(name: "currency_code", type: Types::STRING, length: 3, enumType: CurrencyCode::class)]
    private CurrencyCode $currencyCode;

    #[ORM\Embedded(class: TrialPeriodDays::class, columnPrefix: false)]
    private TrialPeriodDays $trialPeriodDays;

    #[ORM\Embedded(class: PaymentGateway::class, columnPrefix: false)]
    private PaymentGateway $paymentGateway;

    #[ORM\Embedded(class: ExternalId::class, columnPrefix: false)]
    private ExternalId $externalId;

    #[ORM\Column(type: Types::STRING, enumType: OrderStatus::class, name: 'status', length: 20)]
    private OrderStatus $status;

    /** Creation date and time of the entity */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    /** The date and time when the entity was last modified. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class, inversedBy: 'orders')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: PlanSnapshotEntity::class, cascade: ['persist'])]
    #[ORM\JoinColumn(name: "plan_snapshot_id", nullable: false)]
    private PlanSnapshotEntity $plan;

    #[ORM\OneToOne(targetEntity: SubscriptionEntity::class, mappedBy: 'order')]
    private ?SubscriptionEntity $subscription = null;

    #[ORM\ManyToOne(targetEntity: CouponEntity::class)]
    private ?CouponEntity $coupon = null;

    /**
     * @var list<array{name: string, kind: string, rate: float, amount: int}>|null
     */
    #[ORM\Column(type: Types::JSON, name: 'tax_lines', nullable: true)]
    private ?array $taxLines = null;

    /** Held between the payment proof and the fulfillment, then moved to the subscription. */
    #[ORM\Column(type: Types::TEXT, name: 'payment_authorization', nullable: true)]
    private ?string $paymentAuthorization = null;

    #[ORM\Column(type: Types::STRING, name: 'payment_authorization_email', nullable: true)]
    private ?string $paymentAuthorizationEmail = null;

    /** `subscribe` (a period of seats) or `seats` (seats added during the period, at the prorata). */
    #[ORM\Column(type: Types::STRING, name: 'kind', length: 16, options: ['default' => self::SUBSCRIBE])]
    private string $kind = self::SUBSCRIBE;

    #[ORM\Column(type: Types::INTEGER, name: 'creator_seats', options: ['default' => 1])]
    private int $creatorSeats;

    #[ORM\Column(type: Types::INTEGER, name: 'learner_seats', options: ['default' => 0])]
    private int $learnerSeats;

    /** Before discount and tax, computed once: the seats at the price of the plan, or their prorata. */
    #[ORM\Column(type: Types::INTEGER, name: 'subtotal', options: ['default' => 0])]
    private int $subtotal;

    /** Minutes of video bought in advance, for a `credits` order. */
    #[ORM\Column(type: Types::INTEGER, name: 'minutes', options: ['default' => 0])]
    private int $minutes = 0;

    public const SUBSCRIBE = 'subscribe';
    public const SEATS = 'seats';
    public const CREDITS = 'credits';
    public const TOPUP = 'topup';

    /** Credits added to the company by a `topup` order: a pack, or any amount (décision du 06/12). */
    #[ORM\Column(type: Types::DECIMAL, name: 'credits', precision: 20, scale: 6, options: ['default' => '0.000000'])]
    private string $credits = '0';

    public function __construct(
        WorkspaceEntity $workspace,
        PlanEntity|PlanSnapshotEntity $plan,
        CurrencyCode $currencyCode,
        ?TrialPeriodDays $trialPeriodDays = null,
        ?CouponEntity $coupon = null,
        int $creatorSeats = 1,
        int $learnerSeats = 0,
    ) {
        if ($creatorSeats < 1 || $learnerSeats < 0) {
            throw new DomainException('A subscription has at least the Creator seat of its owner.');
        }

        if ($plan->getPrice()->value == 0) {
            $sub = $workspace->getSubscription();

            if ($sub && $sub->getPlan()->getPrice()->value == 0) {
                throw new DomainException('Workspace already has a free subscription');
            }

            if (!$workspace->isEligibleForFreePlan()) {
                throw new DomainException('Workspace is not eligible for a free plan');
            }
        }

        if ($coupon) {
            // This validates the coupon and applies it to the plan
            $plan->applyCoupon($coupon);
        }

        $this->id = new Id();
        $this->currencyCode = $currencyCode;

        $this->trialPeriodDays = $trialPeriodDays
            && $workspace->isEligibleForTrial()
            && $plan->getPrice()->value > 0 ? $trialPeriodDays
            : new TrialPeriodDays();

        $this->paymentGateway = new PaymentGateway();
        $this->externalId = new ExternalId();
        $this->status = OrderStatus::DRAFT;

        $this->createdAt = new DateTimeImmutable();
        $this->workspace = $workspace;
        $this->plan = $plan instanceof PlanEntity ? $plan->getSnapshot() : $plan;
        $this->coupon = $coupon;
        $coupon?->countRedemption();
        $this->creatorSeats = $creatorSeats;
        $this->learnerSeats = $learnerSeats;
        $this->subtotal = $this->plan->seatsPrice($creatorSeats, $learnerSeats);
    }

    /**
     * Seats added during the paid period, as Claude Team: each at the prorata
     * of what is left of the period, charged at once. They count once paid.
     */
    public static function forSeats(SubscriptionEntity $subscription, CurrencyCode $currency, int $creators, int $learners): self
    {
        if ($creators < 0 || $learners < 0 || $creators + $learners === 0) {
            throw new DomainException('Seats are added one at least.');
        }

        $plan = $subscription->getPlan();
        $order = self::during($subscription, $currency, self::SEATS);
        $order->creatorSeats = $creators;
        $order->learnerSeats = $learners;
        $order->subtotal = $creators * $subscription->prorataOf($plan->getPrice()->value)
            + $learners * $subscription->prorataOf($plan->getLearnerSeatPrice());

        return $order;
    }

    /** Minutes of video bought in advance, as the usage credits of Claude: at the price of the plan, valid 12 months. */
    public static function forCredits(SubscriptionEntity $subscription, CurrencyCode $currency, int $minutes): self
    {
        $price = $subscription->getPlan()->getExtraMinutePrice();
        if ($price === null || $minutes < 1) {
            throw new DomainException('This plan sells no minutes in advance, or none were asked.');
        }

        $order = self::during($subscription, $currency, self::CREDITS);
        $order->minutes = $minutes;
        $order->subtotal = $minutes * $price;

        return $order;
    }

    /**
     * Credits bought once, as Avatawork: a pack at its price, or any amount at the rate set by the founder. They come
     * on top of the subscription, which they need.
     */
    public static function forTopUp(SubscriptionEntity $subscription, CurrencyCode $currency, float $credits, int $price): self
    {
        if ($credits <= 0 || !is_finite($credits) || $price < 1) {
            throw new DomainException('A top-up adds credits, for a price.');
        }

        $order = self::during($subscription, $currency, self::TOPUP);
        $order->credits = number_format($credits, 6, '.', '');
        $order->subtotal = $price;

        return $order;
    }

    /** An order during the period of a subscription, which it completes rather than replaces. */
    private static function during(SubscriptionEntity $subscription, CurrencyCode $currency, string $kind): self
    {
        $order = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $order->id = new Id();
        $order->currencyCode = $currency;
        $order->trialPeriodDays = new TrialPeriodDays();
        $order->paymentGateway = new PaymentGateway();
        $order->externalId = new ExternalId();
        $order->status = OrderStatus::DRAFT;
        $order->createdAt = new DateTimeImmutable();
        $order->workspace = $subscription->getWorkspace();
        $order->plan = $subscription->getPlan();
        $order->kind = $kind;
        $order->creatorSeats = 0;
        $order->learnerSeats = 0;

        return $order;
    }

    /**
     * What the next renewal of a card charges: the seats of the next period at
     * the price of the plan, with the coupon and the tax of the first order.
     */
    public static function renewalOf(SubscriptionEntity $subscription): self
    {
        $first = $subscription->getOrder();
        $order = new self(
            $subscription->getWorkspace(),
            $subscription->getPlan(),
            $first?->currencyCode ?? CurrencyCode::XOF,
            creatorSeats: $subscription->nextSeatsOf(true) ?? 1,
            learnerSeats: $subscription->nextSeatsOf(false) ?? 0,
        );
        $order->coupon = $first?->coupon;
        // ponytail: the tax lines of the first order are copied, right while the tax engine is the null one; recompute them when a real engine is set.
        $order->taxLines = $first?->taxLines;

        return $order;
    }

    /** The record of a renewal charged on a card. */
    public static function forRenewal(SubscriptionEntity $subscription, PaymentGateway $gateway, ExternalId $reference): self
    {
        $order = self::renewalOf($subscription);
        $order->pay($gateway, $reference);
        $order->fulfill();

        return $order;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function isForSeats(): bool
    {
        return $this->kind === self::SEATS;
    }

    public function isForCredits(): bool
    {
        return $this->kind === self::CREDITS;
    }

    public function isForTopUp(): bool
    {
        return $this->kind === self::TOPUP;
    }

    public function getCredits(): float
    {
        return (float) $this->credits;
    }

    public function getMinutes(): int
    {
        return $this->minutes;
    }

    public function getCreatorSeats(): int
    {
        return $this->creatorSeats;
    }

    public function getLearnerSeats(): int
    {
        return $this->learnerSeats;
    }

    public function holdPaymentAuthorization(string $encrypted, string $email): void
    {
        $this->paymentAuthorization = $encrypted;
        $this->paymentAuthorizationEmail = $email;
    }

    /** @return array{0:?string,1:?string} */
    public function takePaymentAuthorization(): array
    {
        $held = [$this->paymentAuthorization, $this->paymentAuthorizationEmail];
        $this->paymentAuthorization = null;
        $this->paymentAuthorizationEmail = null;

        return $held;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getCurrencyCode(): CurrencyCode
    {
        return $this->currencyCode;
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

    public function isPaid(): bool
    {
        return in_array(
            $this->status,
            [
                OrderStatus::PROCESSING,
                OrderStatus::COMPLETED,
            ]
        );
    }

    public function isFulfilled(): bool
    {
        return $this->status === OrderStatus::COMPLETED;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getPlan(): PlanSnapshotEntity
    {
        return $this->plan;
    }

    public function getSubscription(): ?SubscriptionEntity
    {
        return $this->subscription;
    }

    public function getCoupon(): ?CouponEntity
    {
        return $this->coupon;
    }

    public function getStatus(): OrderStatus
    {
        return $this->status;
    }

    public function getSubtotal(): Price
    {
        return new Price($this->subtotal);
    }

    public function getDiscount(): Price
    {
        $subtotal = $this->getSubtotal()->value;

        $coupon = $this->coupon;
        $discounted = $coupon ? $coupon->calculateDiscountedAmount($subtotal) : $subtotal;
        return new Price($subtotal - $discounted);
    }

    public function getTaxAmount(): TaxAmount
    {
        if ($this->taxLines === null) {
            return new TaxAmount(0);
        }

        $sum = array_reduce(
            $this->taxLines,
            fn(int $carry, array $l) => $carry + $l['amount'],
            0
        );

        return new TaxAmount($sum);
    }

    /** @return TaxLine[] */
    public function getTaxLines(): array
    {
        if ($this->taxLines === null) {
            return [];
        }

        return array_map(
            fn(array $l) => new TaxLine(
                $l['name'],
                $l['rate'],
                new TaxAmount($l['amount']),
                $l['kind'] ?? 'percent',
            ),
            $this->taxLines
        );
    }

    public function addTax(TaxLine $line): self
    {
        $row = $line->jsonSerialize();
        $this->taxLines = $this->taxLines === null
            ? [$row]
            : [...$this->taxLines, $row];

        return $this;
    }

    public function getTotalPrice(bool $ignoreCouponCycleCount = false): Price
    {
        $tax = $this->getTaxAmount()->value;
        $coupon = $this->coupon;

        if (!$coupon) {
            return new Price($this->subtotal + $tax);
        }

        if (!$ignoreCouponCycleCount && $coupon->getCycleCount()->value !== null) {
            // Limited-cycle coupon and cycle count not ignored:
            // the coupon only covers a finite number of renewals, so the
            // gateway plan must be priced at the full rate. Passing
            // $ignoreCouponCycleCount = true (e.g. for gateways like Paystack
            // that have no native cycle-count support and bake the discounted
            // amount into the plan) bypasses this branch and applies the
            // coupon regardless.
            return new Price($this->subtotal + $tax);
        }

        $salePrice = $coupon->calculateDiscountedAmount($this->subtotal);

        return new Price($salePrice + $tax);
    }

    /**
     * @internal
     */
    public function setSubscription(SubscriptionEntity $subscription): void
    {
        $id = $subscription->getOrder()->getId();

        if ($this->subscription) {
            throw new DomainException('Subscription already set');
        }

        if (!$id->equals($this->id)) {
            throw new DomainException('Subscription order ID does not match');
        }

        $this->subscription = $subscription;
    }

    /**
     * Moves the order to the pending state
     *
     * @throws InvalidOrderStateException
     */
    public function initiatePayment(
        ?PaymentGateway $paymentGateway = null,
        ?ExternalId $externalId = null,
    ): void {
        $allowed = [OrderStatus::DRAFT, OrderStatus::PENDING];
        if (!in_array($this->status, $allowed)) {
            throw new InvalidOrderStateException($this, OrderStatus::PENDING);
        }

        $this->bindPayment($paymentGateway, $externalId);
        $this->status = OrderStatus::PENDING;
    }

    /**
     * Moves the order to the processing state
     * @throws InvalidOrderStateException
     */
    public function pay(
        ?PaymentGateway $paymentGateway = null,
        ?ExternalId $externalId = null,
    ): void {
        if ($this->isFulfilled()) {
            throw new AlreadyFulfilledException($this);
        }

        if ($this->isPaid()) {
            throw new AlreadyPaidException($this);
        }

        $allowed = [OrderStatus::DRAFT, OrderStatus::PENDING];
        if (!in_array($this->status, $allowed)) {
            throw new InvalidOrderStateException($this, OrderStatus::PROCESSING);
        }

        $this->bindPayment($paymentGateway, $externalId);
        $this->status = OrderStatus::PROCESSING;
    }

    /**
     * Moves the order to the completed state
     *
     * @throws InvalidOrderStateException
     */
    public function fulfill(): void
    {
        if ($this->isFulfilled()) {
            throw new AlreadyFulfilledException($this);
        }

        if ($this->status !== OrderStatus::PROCESSING) {
            throw new InvalidOrderStateException($this, OrderStatus::COMPLETED);
        }

        $this->status = OrderStatus::COMPLETED;
    }

    /**
     * Moves the order to the cancelled state
     *
     * @throws InvalidOrderStateException
     */
    public function cancel(): void
    {
        $allowed = [OrderStatus::DRAFT, OrderStatus::PENDING];
        if (!in_array($this->status, $allowed)) {
            throw new InvalidOrderStateException($this, OrderStatus::CANCELLED);
        }

        $this->status = OrderStatus::CANCELLED;
    }

    private function bindPayment(
        ?PaymentGateway $paymentGateway,
        ?ExternalId $externalId,
    ): void {
        $boundGateway = $this->paymentGateway->value;
        $newGateway = $paymentGateway?->value;

        if (
            $boundGateway !== null
            && $newGateway !== null
            && $boundGateway !== $newGateway
        ) {
            throw new PaymentBindingMismatchException($this, 'gateway');
        }

        $boundExternalId = $this->externalId->value;
        $newExternalId = $externalId?->value;

        if (
            $boundExternalId !== null
            && $newExternalId !== null
            && $boundExternalId !== $newExternalId
        ) {
            throw new PaymentBindingMismatchException($this, 'reference');
        }

        if ($boundGateway === null && $newGateway !== null) {
            $this->paymentGateway = $paymentGateway;
        }

        if ($boundExternalId === null && $newExternalId !== null) {
            $this->externalId = $externalId;
        }
    }
}
