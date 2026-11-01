<?php

declare(strict_types=1);

namespace Workspace\Domain\Entities;

use Ai\Domain\Services\RetiredModelPolicy;

use Ai\Domain\ValueObjects\Model;
use Assistant\Domain\Entities\AssistantEntity;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\CreditCount;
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
use Stat\Domain\Entities\UsageStatEntity;
use Traversable;
use User\Domain\Entities\UserEntity;
use Voice\Domain\Entities\VoiceEntity;
use Workspace\Domain\Exceptions\InvitationEmailMismatchException;
use Workspace\Domain\Exceptions\InvitationNotFoundException;
use Workspace\Domain\Exceptions\MemberAlreadyJoinedException;
use Workspace\Domain\Exceptions\MemberCapExceededException;
use Workspace\Domain\Exceptions\WorkspaceUserNotFoundException;
use Workspace\Domain\ValueObjects\Address;
use Workspace\Domain\ValueObjects\ApiKey;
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

    #[ORM\Embedded(class: CreditCount::class, columnPrefix: 'credit_')]
    protected CreditCount $creditCount;

    #[ORM\Embedded(class: CreditCount::class, columnPrefix: 'allocated_credit_')]
    protected CreditCount $allocated;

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

    /** What this workspace calls its teams, e.g. « BU » (trou n°7). Null = « Team ». */
    #[ORM\Column(name: 'team_label_singular', type: Types::STRING, length: 40, nullable: true)]
    private ?string $teamLabelSingular = null;

    #[ORM\Column(name: 'team_label_plural', type: Types::STRING, length: 40, nullable: true)]
    private ?string $teamLabelPlural = null;

    #[ORM\Embedded(class: ApiKey::class, columnPrefix: 'openai_')]
    private ApiKey $openaiApiKey;

    #[ORM\Embedded(class: ApiKey::class, columnPrefix: 'anthropic_')]
    private ApiKey $anthropicApiKey;

    /** Creation date and time of the entity */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    /** The date and time when the entity was last modified. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    /** The date and time when the entity was last modified. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'credits_adjusted_at', nullable: true)]
    private ?DateTimeInterface $creditsAdjustedAt = null;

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

    /** @var Collection<int,UsageStatEntity> */
    #[ORM\OneToMany(targetEntity: UsageStatEntity::class, mappedBy: 'workspace')]
    private Collection $stats;

    /** @var Collection<int,VoiceEntity> */
    #[ORM\OneToMany(targetEntity: VoiceEntity::class, mappedBy: 'workspace', cascade: ['persist', 'remove'])]
    private Collection $voices;

    /** @var Collection<int,AssistantEntity> */
    #[ORM\OneToMany(targetEntity: AssistantEntity::class, mappedBy: 'workspace', cascade: ['persist', 'remove'])]
    private Collection $assistants;

    #[ORM\OneToOne(targetEntity: SubscriptionEntity::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?SubscriptionEntity $subscription = null;

    #[ORM\Column(name: 'usage_session_resets_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $usageSessionResetsAt = null;

    #[ORM\Embedded(class: CreditCount::class, columnPrefix: 'usage_session_credit_')]
    private CreditCount $usageSessionCredits;

    public function __construct(
        UserEntity $user,
        Name $name,
        WorkspaceKind $kind = WorkspaceKind::SHARED,
    )
    {
        $this->id = new Id();
        $this->name = $name;
        $this->kind = $kind;
        $this->creditCount = new CreditCount(0);
        $this->openaiApiKey = new ApiKey();
        $this->anthropicApiKey = new ApiKey();
        $this->createdAt = new DateTimeImmutable();
        $this->owner = $user;
        $this->users = new ArrayCollection();
        $this->invitations = new ArrayCollection();
        $this->subscriptions = new ArrayCollection();
        $this->orders = new ArrayCollection();
        $this->stats = new ArrayCollection();
        $this->voices = new ArrayCollection();
        $this->assistants = new ArrayCollection();
        $this->allocated = new CreditCount(0);
        $this->usageSessionCredits = new CreditCount(0);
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

    public function getCreditCount(): CreditCount
    {
        return $this->creditCount;
    }

    public function setCreditCount(CreditCount $count): self
    {
        $this->creditCount = $count;
        $this->creditsAdjustedAt = new DateTime();
        return $this;
    }

    public function getTotalCreditCount(): CreditCount
    {
        $sub = $this->getSubscription();

        $totalCreditCount = $this->getCreditCount()->value;
        if (!is_null($totalCreditCount) && $sub) {
            $subCreditCount = $sub->getCredit()->value;

            $totalCreditCount = is_null($subCreditCount)
                ? null : (float) $totalCreditCount + (float) $subCreditCount;
        }

        return new CreditCount(is_null($totalCreditCount) ? null : (float) $totalCreditCount);
    }

    public function addCredits(CreditCount $count): self
    {
        if (is_null($count->value) || is_null($this->creditCount->value)) {
            $this->creditCount = new CreditCount(); // Unlimited
            return $this;
        }

        $this->creditCount = new CreditCount(
            (float) $this->creditCount->value + (float) $count->value
        );

        return $this;
    }

    public function deductCredit(
        CreditCount $count,
        bool $allowNegative = false
    ): self {
        if ($this->subscription) {
            $count = $this->subscription->deductCredit($count);
        }

        if ((float) $count->value <= 0) {
            return $this;
        }

        if ($this->creditCount->value === null) {
            // Has unlimited add-on credits
            return $this;
        }

        $val = (float) $this->creditCount->value - (float) $count->value;
        if ($val < 0 && !$allowNegative) {
            $val = 0;
        }

        $this->creditCount = new CreditCount($val);
        return $this;
    }

    public function deductAddonCredit(
        CreditCount $count,
        bool $allowNegative = false
    ): self {
        if ((float) $count->value <= 0 || $this->creditCount->value === null) {
            return $this;
        }

        $value = (float) $this->creditCount->value - (float) $count->value;
        if ($value < 0 && !$allowNegative) {
            $value = 0;
        }

        $this->creditCount = new CreditCount($value);

        return $this;
    }

    public function allocate(CreditCount $count): self
    {
        if ($count->value < 0) {
            throw new DomainException('Allocated credit cannot be negative');
        }

        if (!$this->hasSufficientCredit($count)) {
            throw new DomainException('Insufficient credit to allocate');
        }

        $this->allocated = new CreditCount(
            (float) $this->allocated->value + (float) $count->value
        );

        return $this;
    }

    public function unallocate(CreditCount $count): self
    {
        $this->allocated = new CreditCount(
            (float) $this->allocated->value - (float) $count->value
        );

        if ($this->allocated->value < 0) {
            $this->allocated = new CreditCount(0);
        }

        return $this;
    }

    public function hasSufficientCredit(CreditCount $count): bool
    {
        return
            is_null($this->getTotalCreditCount()->value)
            // Compare at the persisted DECIMAL scale. Binary subtraction can
            // otherwise reject a reservation equal to the remaining balance.
            || round((float) $this->getTotalCreditCount()->value
                - (float) $this->allocated->value, 11) >= round((float) $count->value, 11);
    }

    public function getAllocatedCreditCount(): CreditCount
    {
        return $this->allocated;
    }

    /**
     * Replaces the balances with the values just read from the locked row.
     * Reserved to the credit ledger (C2-31): Doctrine cannot refresh these
     * embedded, read-only values in place.
     */
    public function reloadCredits(
        CreditCount $credits,
        CreditCount $allocated,
        CreditCount $usageSessionCredits,
        ?DateTimeImmutable $usageSessionResetsAt,
    ): void {
        $this->creditCount = $credits;
        $this->allocated = $allocated;
        $this->usageSessionCredits = $usageSessionCredits;
        $this->usageSessionResetsAt = $usageSessionResetsAt;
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

    /** @return array{singular:?string,plural:?string} */
    public function getTeamLabels(): array
    {
        return ['singular' => $this->teamLabelSingular, 'plural' => $this->teamLabelPlural];
    }

    /** Blank names fall back to « Team » and « Teams ». */
    public function setTeamLabels(?string $singular, ?string $plural): self
    {
        $this->teamLabelSingular = trim((string) $singular) === '' ? null : mb_substr(trim((string) $singular), 0, 40);
        $this->teamLabelPlural = trim((string) $plural) === '' ? null : mb_substr(trim((string) $plural), 0, 40);
        return $this;
    }

    public function getOpenaiApiKey(): ApiKey
    {
        return $this->openaiApiKey;
    }

    public function setOpenaiApiKey(ApiKey $key): self
    {
        $this->openaiApiKey = $key;
        return $this;
    }

    public function getAnthropicApiKey(): ApiKey
    {
        return $this->anthropicApiKey;
    }

    public function setAnthropicApiKey(ApiKey $key): self
    {
        $this->anthropicApiKey = $key;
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

    public function getCreditsAdjustedAt(): ?DateTimeInterface
    {
        return $this->creditsAdjustedAt;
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

        $snapshot = $sub->getPlan();
        $balance = $this->getCreditCount();

        if ($balance->value !== null && (float) $balance->value < 0) {
            $max = $snapshot->getCreditCount();
            $debt = abs((float) $balance->value);

            if ($debt <= (float) $max->value) {
                $sub->deductCredit(new CreditCount($debt));
            } else {
                $sub->deductCredit($max);
            }

            $this->addCredits($sub->getUsageCount());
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

    public function getUsageSessionResetsAt(): ?DateTimeImmutable
    {
        $this->expireUsageSessionIfNeeded();
        return $this->usageSessionResetsAt;
    }

    public function getUsageSessionCredits(): CreditCount
    {
        $this->expireUsageSessionIfNeeded();
        return $this->usageSessionCredits;
    }

    public function clearUsageSession(): self
    {
        $this->usageSessionResetsAt = null;
        $this->usageSessionCredits = new CreditCount(0);

        return $this;
    }

    public function startUsageSession(DateTimeImmutable $resetsAt): self
    {
        $this->usageSessionResetsAt = $resetsAt;
        $this->usageSessionCredits = new CreditCount(0);

        return $this;
    }

    public function addUsageSessionCredits(CreditCount $credits): self
    {
        if ($credits->value === null || (float) $credits->value <= 0) {
            return $this;
        }

        $this->usageSessionCredits = new CreditCount(
            (float) $this->usageSessionCredits->value + (float) $credits->value
        );

        return $this;
    }

    private function expireUsageSessionIfNeeded(): void
    {
        if (
            $this->usageSessionResetsAt !== null
            && new DateTimeImmutable('now') >= $this->usageSessionResetsAt
        ) {
            $this->clearUsageSession();
        }
    }

    /**
     * @return Traversable<OrderEntity>
     */
    public function getOrders(): Traversable
    {
        return $this->orders->getIterator();
    }

    /**
     * @return Traversable<UsageStatEntity>
     */
    public function getStats(): Traversable
    {
        return $this->stats->getIterator();
    }

    public function getVoiceCount(): int
    {
        return $this->voices->count();
    }

    public function getAssistantCount(): int
    {
        return $this->assistants->count();
    }

    public function isVoiceCapExceeded(): bool
    {
        if (!$this->subscription) {
            return true;
        }

        $plan = $this->getSubscription()->getPlan();
        $cap = $plan->getConfig()->voiceover->cap;

        if ($cap === null) {
            // Unliomited
            return false;
        }

        if ($cap === 0) {
            // Voice cloning is disabled for this plan
            return true;
        }

        return $this->getVoiceCount() >= $cap;
    }

    public function isAssistantCapExceeded(): bool
    {
        if (!$this->subscription) {
            return true;
        }

        $plan = $this->getSubscription()->getPlan();
        $cap = $plan->getConfig()->chat->cap;

        if ($cap === null) {
            // Unlimited
            return false;
        }

        if ($cap === 0) {
            // Custom assistants are disabled for this plan
            return true;
        }

        return $this->getAssistantCount() >= $cap;
    }

    public function isModelGranted(string|Model $model): bool
    {
        $key = $model instanceof Model ? $model->value : $model;
        if (RetiredModelPolicy::isRetired($key)) {
            return false;
        }
        $sub = $this->getSubscription();

        if (!$sub) {
            return true;
        }

        $config = $sub->getPlan()->getConfig();

        return $config->models === null
            || (isset($config->models[$key]) && $config->models[$key]);
    }
}
