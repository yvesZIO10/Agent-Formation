<?php

declare(strict_types=1);

namespace Billing\Domain\Entities;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;

#[ORM\Entity]
#[ORM\Table(name: 'plan_snapshot')]
#[ORM\HasLifecycleCallbacks]
class PlanSnapshotEntity extends AbstractPlanSuperclass
{
    #[ORM\ManyToOne(targetEntity: PlanEntity::class, inversedBy: 'snapshots')]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?PlanEntity $plan = null;

    public function __construct(
        PlanEntity $plan
    ) {
        $this->id = new Id();
        $this->title = $plan->getTitle();
        $this->description = $plan->getDescription();
        $this->icon = $plan->getIcon();
        $this->featureList = $plan->getFeatureList();
        $this->price = $plan->getPrice();
        $this->learnerSeatPrice = $plan->getLearnerSeatPrice();
        $this->creatorCredits = $plan->getCreatorCredits();
        $this->learnerCredits = $plan->getLearnerCredits();
        $this->billingCycle = $plan->getBillingCycle();
        $this->memberCap = $plan->getMemberCap();
        $this->creatorCap = $plan->getCreatorCap();
        $this->storageCapBytes = $plan->getStorageCapBytes();
        $this->tier = $plan->getTier();
        $this->featureFlags = $plan->getFeatureFlags();
        $this->config = $plan->getRawConfig();
        $this->createdAt = new DateTimeImmutable();
        $this->plan = $plan;
    }

    public function getPlan(): ?PlanEntity
    {
        return $this->plan;
    }

    public function resync()
    {
        $this->title = $this->plan->getTitle();
        $this->description = $this->plan->getDescription();
        $this->icon = $this->plan->getIcon();
        $this->featureList = $this->plan->getFeatureList();
        $this->memberCap = $this->plan->getMemberCap();
        $this->creatorCap = $this->plan->getCreatorCap();
        $this->storageCapBytes = $this->plan->getStorageCapBytes();
        $this->creatorCredits = $this->plan->getCreatorCredits();
        $this->learnerCredits = $this->plan->getLearnerCredits();
        $this->tier = $this->plan->getTier();
        $this->featureFlags = $this->plan->getFeatureFlags();
        $this->config = $this->plan->getRawConfig();
        $this->resolvedConfigCache = null;
    }

    public function unlink(): void
    {
        $this->plan = null;
    }
}
