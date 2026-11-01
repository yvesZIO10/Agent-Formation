<?php

declare(strict_types=1);

namespace Workspace\Domain\Entities;


use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Exception;
use Shared\Domain\ValueObjects\Id;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Exceptions\InvitationEmailMismatchException;
use Workspace\Domain\Exceptions\InvitationNotFoundException;
use Workspace\Domain\Exceptions\MemberAlreadyJoinedException;
use Workspace\Domain\Exceptions\MemberCapExceededException;
use Workspace\Domain\Exceptions\WorkspaceUserNotFoundException;
use Workspace\Domain\ValueObjects\Address;
use Workspace\Domain\ValueObjects\Email;
use Workspace\Domain\ValueObjects\Name;
use Workspace\Domain\ValueObjects\WorkspaceKind;

#[ORM\Entity]
#[ORM\Table(name: 'workspace')]
#[ORM\HasLifecycleCallbacks]
class WorkspaceEntity
{
    /** A unique numeric identifier of the entity. */
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Embedded(class: Name::class, columnPrefix: false)]
    private Name $name;

    #[ORM\Column(type: Types::BOOLEAN, name: 'is_trialed', options: ['default' => false])]
    private bool $isTrialed = false;

    #[ORM\Column(name: 'authz_version', type: Types::INTEGER, options: ['default' => 1])]
    private int $authzVersion = 1;

    #[ORM\Column(name: 'kind', type: Types::STRING, length: 16, enumType: WorkspaceKind::class, options: ['default' => 'shared'])]
    private WorkspaceKind $kind;

    #[ORM\Column(name: 'kind_review_required', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $kindReviewRequired = false;

    #[ORM\Column(type: Types::JSON, name: "address", nullable: true)]
    protected null|array|Address $address = null;

    /** Creation date and time of the entity */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    /** The date and time when the entity was last modified. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class, inversedBy: 'ownedWorkspaces')]
    private UserEntity $owner;

    /** @var Collection<int,UserEntity> */
    #[ORM\ManyToMany(targetEntity: UserEntity::class, inversedBy: 'workspaces')]
    #[ORM\JoinTable(name: 'workspace_user')]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id')]
    #[ORM\InverseJoinColumn(name: 'user_id', referencedColumnName: 'id')]
    private Collection $users;

    /** @var Collection<int,WorkspaceInvitationEntity> */
    #[ORM\OneToMany(targetEntity: WorkspaceInvitationEntity::class, mappedBy: 'workspace', orphanRemoval: true, cascade: ['persist', 'remove'])]
    private Collection $invitations;

    /** @var Collection<int,SubscriptionEntity> */
    #[ORM\OneToMany(targetEntity: SubscriptionEntity::class, mappedBy: 'workspace', cascade: ['persist', 'remove'])]
    private Collection $subscriptions;

    /** @var Collection<int,OrderEntity> */
    #[ORM\OneToMany(targetEntity: OrderEntity::class, mappedBy: 'workspace', cascade: ['persist', 'remove'])]
    private Collection $orders;

    #[ORM\OneToOne(targetEntity: SubscriptionEntity::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?SubscriptionEntity $subscription = null;

    public function __construct(
        UserEntity $user,
        Name $name,
        WorkspaceKind $kind = WorkspaceKind::SHARED,
    )
    {
        $this->id = new Id();
        $this->name = $name;
        $this->kind = $kind;
        $this->createdAt = new DateTimeImmutable();
        $this->owner = $user;
        $this->users = new ArrayCollection();
        $this->invitations = new ArrayCollection();
        $this->subscriptions = new ArrayCollection();
        $this->orders = new ArrayCollection();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getAuthzVersion(): int
    {
        return $this->authzVersion;
    }

    public function revokeAuthorizations(): void
    {
        $this->authzVersion++;
    }

    public function getName(): Name
    {
        return $this->name;
    }

    public function setName(Name $name): self
    {
        $this->name = $name;
        return $this;
    }

    public function getKind(): WorkspaceKind
    {
        return $this->kind;
    }

    public function isPersonal(): bool
    {
        return $this->kind === WorkspaceKind::PERSONAL;
    }

    public function isShared(): bool
    {
        return $this->kind === WorkspaceKind::SHARED;
    }

    public function requiresKindReview(): bool
    {
        return $this->kindReviewRequired;
    }

    public function classifyAs(WorkspaceKind $kind, bool $reviewRequired = false): self
    {
        if ($kind === WorkspaceKind::PERSONAL) {
            if (iterator_count($this->getUsers()) > 0 || iterator_count($this->getInvitations()) > 0) {
                throw new DomainException('A personal workspace cannot contain members or invitations.');
            }
        }

        $this->kind = $kind;
        $this->kindReviewRequired = $reviewRequired;
        $this->revokeAuthorizations();

        return $this;
    }

    public function isEligibleForTrial(): bool
    {
        return !$this->isTrialed;
    }

    public function isEligibleForFreePlan(): bool
    {
        $owner = $this->owner;

        foreach ($owner->getOwnedWorkspaces() as $ws) {
            if (!$ws->getSubscription()) {
                continue;
            }

            if ($ws->getId()->equals($this->id)) {
                continue;
            }

            if ($ws->getSubscription()->getPlan()->getPrice()->value == 0) {
                return false;
            }
        }

        return true;
    }

    public function getAddress(): ?Address
    {
        if (is_array($this->address)) {
            $this->address = new Address($this->address);
        }

        return $this->address;
    }

    public function setAddress(Address $address): self
    {
        $this->address = $address;
        return $this;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function getOwner(): UserEntity
    {
        return $this->owner;
    }

    public function setOwner(UserEntity|Id $owner): self
    {
        if ($owner instanceof Id) {
            $owner = $this->getUserById($owner);
        }

        if (
            $owner->getId()->getValue()->toString()
            === $this->owner->getId()->getValue()->toString()
        ) {
            return $this;
        }

        $this->addUser($this->owner);
        $this->removeUser($owner);
        $this->owner = $owner;

        return $this;
    }

    /**
     * @return Traversable<UserEntity>
     * @throws Exception
     */
    public function getUsers(): Traversable
    {
        return $this->users->getIterator();
    }

    public function addUser(UserEntity $user): self
    {
        $this->users->add($user);
        return $this;
    }

    public function hasUser(UserEntity|Id $user): bool
    {
        $userId = $user instanceof UserEntity ? $user->getId() : $user;

        if ($this->owner->getId()->equals($userId)) {
            return true;
        }

        /** @var UserEntity */
        foreach ($this->users as $member) {
            if ($member->getId()->equals($userId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws WorkspaceUserNotFoundException
     * @throws Exception
     */
    public function removeUser(UserEntity|Id $user): self
    {
        if ($user instanceof Id) {
            $user = $this->getUserById($user);
        }

        $this->users->removeElement($user);

        foreach ($user->getOwnedWorkspaces() as $ownedWorkspace) {
            $user->setCurrentWorkspace($ownedWorkspace);
            break;
        }

        return $this;
    }

    /**
     * @throws WorkspaceUserNotFoundException
     */
    private function getUserById(Id $id): UserEntity
    {
        /** @var UserEntity */
        foreach ($this->users as $user) {
            if ($user->getId()->getValue() == $id->getValue()) {
                return $user;
            }
        }

        throw new WorkspaceUserNotFoundException($id);
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }

    /**
     * @return Traversable<WorkspaceInvitationEntity>
     * @throws Exception
     */
    public function getInvitations(): Traversable
    {
        return $this->invitations->getIterator();
    }

    /**
     * @throws MemberAlreadyJoinedException
     */
    public function invite(Email $email): WorkspaceInvitationEntity
    {
        if ($this->owner->getEmail()?->value === $email->value) {
            throw new MemberAlreadyJoinedException($email);
        }

        // Check if member is already in workspace
        foreach ($this->users as $user) {
            if ($user->getEmail()?->value === $email->value) {
                throw new MemberAlreadyJoinedException($email);
            }
        }

        foreach ($this->invitations as $invitation) {
            if ($invitation->getEmail()->value == $email->value) {
                return $invitation;
            }
        }

        $plan = $this->getSubscription()?->getPlan();
        $cap = $plan?->getMemberCap()->value;

        if (
            $cap !== null
            && $cap <= $this->users->count() + $this->invitations->count()
        ) {
            throw new MemberCapExceededException();
        }

        $invitation = new WorkspaceInvitationEntity($this, $email);
        $this->invitations->add($invitation);

        return $invitation;
    }

    /**
     * @throws InvitationNotFoundException
     */
    public function removeInvitation(WorkspaceInvitationEntity|Id $invitation): self
    {
        if ($invitation instanceof Id) {
            $invitation = $this->getInvitationById($invitation);
        }

        $this->invitations->removeElement($invitation);
        return $this;
    }

    /**
     * @throws InvitationNotFoundException
     * @throws InvitationEmailMismatchException
     */
    public function acceptInvitation(
        WorkspaceInvitationEntity|Id $invitation,
        UserEntity $user
    ): self {
        if ($invitation instanceof Id) {
            $invitation = $this->getInvitationById($invitation);
        }

        $email = $user->getEmail()?->value;
        if (
            $email === null
            || mb_strtolower($invitation->getEmail()->value) !== mb_strtolower($email)
        ) {
            throw new InvitationEmailMismatchException($invitation->getEmail()->value, false);
        }

        if (!$user->hasVerifiedContactEmail()) {
            throw new InvitationEmailMismatchException($invitation->getEmail()->value, true);
        }

        $this->invitations->removeElement($invitation);
        $this->addUser($user);

        return $this;
    }

    /**
     * @throws InvitationNotFoundException
     */
    public function getInvitationById(Id $id): WorkspaceInvitationEntity
    {
        /** @var WorkspaceInvitationEntity */
        foreach ($this->invitations as $invitation) {
            if ($invitation->getId()->getValue() == $id->getValue()) {
                return $invitation;
            }
        }

        throw new InvitationNotFoundException($id);
    }

    public function addSubscription(SubscriptionEntity $sub): self
    {
        $this->subscriptions->add($sub);
        return $this;
    }

    public function subscribe(SubscriptionEntity $sub): self
    {
        $this->subscription = $sub;

        if ($sub->getTrialPeriodDays()->value > 0) {
            $this->isTrialed = true;
        }

        return $this;
    }

    public function removeSubscription(): self
    {
        $this->subscription = null;
        return $this;
    }

    public function getSubscription(): ?SubscriptionEntity
    {
        return $this->subscription;
    }

    /**
     * @return Traversable<OrderEntity>
     */
    public function getOrders(): Traversable
    {
        return $this->orders->getIterator();
    }
}
