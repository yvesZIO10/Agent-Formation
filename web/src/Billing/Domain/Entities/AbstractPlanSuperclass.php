<?php

declare(strict_types=1);

namespace Billing\Domain\Entities;

use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Description;
use Billing\Domain\ValueObjects\FeatureList;
use Billing\Domain\ValueObjects\Icon;
use Billing\Domain\ValueObjects\MemberCap;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use DateTime;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;

/**
 * Not a MappedSuperclass on purpose: the metadata cache of Doctrine forgets
 * columnPrefix: false on those, and a concrete class mapped later from the
 * cached parent looks for id_id. The protected fields map on each entity.
 */
abstract class AbstractPlanSuperclass
{
    /**  A unique numeric identifier of the entity. */
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    protected Id $id;

    #[ORM\Embedded(class: Title::class, columnPrefix: false)]
    protected Title $title;

    #[ORM\Embedded(class: Description::class, columnPrefix: false)]
    protected Description $description;

    #[ORM\Embedded(class: Icon::class, columnPrefix: false)]
    protected Icon $icon;

    #[ORM\Embedded(class: FeatureList::class, columnPrefix: false)]
    protected FeatureList $featureList;

    /**
     * Per seat and per cycle, as Claude Team (décision du 10/11): this is the
     * price of a Creator seat, the one of the owner, admins and creators.
     */
    #[ORM\Embedded(class: Price::class, columnPrefix: false)]
    protected Price $price;

    /** The price of a Learner seat per cycle: a small price (décision du 10/11). */
    #[ORM\Column(name: 'learner_seat_price', type: Types::INTEGER, options: ['default' => 0])]
    protected int $learnerSeatPrice = 0;

    /**
     * Credits given every 30 days per Creator seat, to the company (décision du 06/12, set by the founder). For a
     * pack, a one-time plan, the credits it adds once.
     */
    #[ORM\Column(name: 'creator_credits', type: Types::INTEGER, options: ['default' => 0])]
    protected int $creatorCredits = 0;

    /** Credits given every 30 days per Learner seat, to the company. */
    #[ORM\Column(name: 'learner_credits', type: Types::INTEGER, options: ['default' => 0])]
    protected int $learnerCredits = 0;

    #[ORM\Column(type: Types::STRING, name: 'billing_cycle', enumType: BillingCycle::class, nullable: true)]
    protected BillingCycle $billingCycle;

    /** People in the workspace, owner excluded: the plan bounds the seats one buys. */
    #[ORM\Embedded(class: MemberCap::class, columnPrefix: false)]
    protected MemberCap $memberCap;

    /** The Creator seats one can have at most, the owner included: 1 for a plan tried alone. Null: unlimited. */
    #[ORM\Column(name: 'creator_cap', type: Types::INTEGER, nullable: true)]
    protected ?int $creatorCap = null;

    /** Bytes per Creator seat, pooled for the workspace. Null: unlimited. */
    #[ORM\Column(name: 'storage_cap_bytes', type: Types::BIGINT, nullable: true)]
    protected ?int $storageCapBytes = null;

    /** Plan tier governing feature entitlements (`standard`, `pro`, `enterprise`) (Lot 11, PR 11.3). */
    #[ORM\Column(name: 'tier', type: Types::STRING, length: 24, options: ['default' => 'standard'])]
    protected string $tier = 'standard';

    /**
     * Optional per-plan capability overrides (`feature => bool`). Null inherits all defaults of `$tier`.
     *
     * @var array<string,bool>|null
     */
    #[ORM\Column(name: 'feature_flags', type: Types::JSON, nullable: true)]
    protected ?array $featureFlags = null;

    /**
     * Structured per-plan configuration (`modules`, `capabilities`, `quotas`, `models`).
     * Null inherits tier defaults + optional legacy `$featureFlags`.
     *
     * @var array<string,mixed>|null
     */
    #[ORM\Column(name: 'config', type: Types::JSON, nullable: true)]
    protected ?array $config = null;

    /** Non-mapped cache so reading resolved config never marks the entity dirty in Doctrine. */
    protected ?PlanConfig $resolvedConfigCache = null;

    /** Creation date and time of the entity */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    protected DateTimeInterface $createdAt;

    /** The date and time when the entity was last modified. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    protected ?DateTimeInterface $updatedAt = null;

    public function getId(): Id
    {
        return $this->id;
    }

    public function getTitle(): Title
    {
        return $this->title;
    }

    public function getDescription(): Description
    {
        return $this->description;
    }

    public function getIcon(): Icon
    {
        return $this->icon;
    }

    public function getFeatureList(): FeatureList
    {
        return $this->featureList;
    }

    public function getPrice(): Price
    {
        return $this->price;
    }

    public function getLearnerSeatPrice(): int
    {
        return $this->learnerSeatPrice;
    }

    public function getCreatorCredits(): int
    {
        return $this->creatorCredits;
    }

    public function getLearnerCredits(): int
    {
        return $this->learnerCredits;
    }

    /** What the seats cost for one cycle. */
    public function seatsPrice(int $creators, int $learners): int
    {
        return $creators * $this->price->value + $learners * $this->learnerSeatPrice;
    }

    public function getBillingCycle(): BillingCycle
    {
        return $this->billingCycle;
    }

    public function getMemberCap(): MemberCap
    {
        return $this->memberCap;
    }

    public function getCreatorCap(): ?int
    {
        return $this->creatorCap;
    }

    public function getStorageCapBytes(): ?int
    {
        return $this->storageCapBytes;
    }

    public function getTier(): string
    {
        return $this->tier;
    }

    /** @return array<string,bool>|null */
    public function getFeatureFlags(): ?array
    {
        return $this->featureFlags;
    }

    /** @return array<string,mixed>|null */
    public function getRawConfig(): ?array
    {
        return $this->config;
    }

    public function getResolvedConfig(): PlanConfig
    {
        return $this->resolvedConfigCache ??= PlanEntitlements::resolveConfig(
            $this->tier,
            $this->featureFlags,
            $this->config,
        );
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
}
