<?php

declare(strict_types=1);

namespace Workspace\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\Name;
use Workspace\Domain\ValueObjects\WorkspaceMembershipOrigin;

#[ORM\Entity]
#[ORM\Table(name: 'team')]
#[ORM\UniqueConstraint(name: 'UNIQ_TEAM_NAME', columns: ['workspace_id', 'name'])]
#[ORM\HasLifecycleCallbacks]
class TeamEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class, inversedBy: 'teams')]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\Embedded(class: Name::class, columnPrefix: false)]
    private Name $name;

    /** @var Collection<int,TeamMembershipEntity> */
    #[ORM\OneToMany(targetEntity: TeamMembershipEntity::class, mappedBy: 'team', orphanRemoval: true, cascade: ['persist', 'remove'])]
    private Collection $memberships;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    public function __construct(WorkspaceEntity $workspace, Name $name)
    {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->name = $name;
        $this->memberships = new ArrayCollection();
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getName(): Name
    {
        return $this->name;
    }

    public function rename(Name $name): void
    {
        $this->name = $name;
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

    /** @return Traversable<UserEntity> */
    public function getUsers(): Traversable
    {
        foreach ($this->memberships as $membership) {
            yield $membership->getUser();
        }
    }

    public function addUser(UserEntity $user, WorkspaceMembershipOrigin $origin = WorkspaceMembershipOrigin::LOCAL): void
    {
        if ($this->membershipOf($user->getId()) === null) {
            $this->memberships->add(new TeamMembershipEntity($this, $this->workspace, $user, $origin));
        }
    }

    /** Marked lead, or no longer: a member of the team only; false for anyone else. */
    public function setLead(Id $userId, bool $lead): bool
    {
        $membership = $this->membershipOf($userId);
        $membership?->lead($lead);

        return $membership !== null;
    }

    public function hasMember(Id $userId): bool
    {
        return $this->membershipOf($userId) !== null;
    }

    public function isLedBy(Id $userId): bool
    {
        return $this->membershipOf($userId)?->isLead() === true;
    }

    /** @return list<string> the ids of its leads */
    public function getLeadIds(): array
    {
        $ids = [];
        foreach ($this->memberships as $membership) {
            if ($membership->isLead()) {
                $ids[] = (string) $membership->getUser()->getId();
            }
        }

        return $ids;
    }

    public function removeUser(Id $userId): void
    {
        $membership = $this->membershipOf($userId);
        if ($membership !== null) {
            $this->memberships->removeElement($membership);
        }
    }

    private function membershipOf(Id $userId): ?TeamMembershipEntity
    {
        foreach ($this->memberships as $membership) {
            if ($membership->getUser()->getId()->equals($userId)) {
                return $membership;
            }
        }

        return null;
    }
}
