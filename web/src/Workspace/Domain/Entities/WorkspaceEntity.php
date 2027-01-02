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
use Workspace\Domain\Exceptions\SeatsExhaustedException;
use Workspace\Domain\Exceptions\WorkspaceUserNotFoundException;
use Workspace\Domain\ValueObjects\Address;
use Workspace\Domain\ValueObjects\Email;
use Workspace\Domain\ValueObjects\Name;
use Workspace\Domain\ValueObjects\WorkspaceKind;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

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

    /** On the row itself: the free plan rule reads across the owner's workspaces. */
    #[ORM\Column(type: Types::BOOLEAN, name: 'is_on_free_plan', options: ['default' => false])]
    private bool $isOnFreePlan = false;

    #[ORM\Column(name: 'authz_version', type: Types::INTEGER, options: ['default' => 1])]
    private int $authzVersion = 1;

    #[ORM\Column(name: 'kind', type: Types::STRING, length: 16, enumType: WorkspaceKind::class, options: ['default' => 'shared'])]
    private WorkspaceKind $kind;

    #[ORM\Column(name: 'kind_review_required', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $kindReviewRequired = false;

    /** Lot 14, PR 14.4: Opt-in automatic PII blur on local agent & Cloud Capture (Enterprise tier, default OFF). */
    #[ORM\Column(name: 'auto_pii_blur', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $autoPiiBlur = false;

    /** @var list<string>|null Lot 16, PR 16.2: Enterprise domain allowlist for the Chrome/Edge Copilot extension. */
    #[ORM\Column(name: 'copilot_allowed_domains', type: Types::JSON, nullable: true)]
    private ?array $copilotAllowedDomains = null;

    /** Lot 16, PR 16.3: Opt-in on-demand visual capture on explicit learner click for Windows Desktop Copilot (Enterprise, default OFF). */
    #[ORM\Column(name: 'copilot_desktop_visual_opt_in', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $copilotDesktopVisualOptIn = false;

    /** Where the logo of the company is kept in the media bucket (lot 5, D), or null. */
    #[ORM\Column(name: 'logo_key', type: Types::STRING, length: 255, nullable: true)]
    private ?string $logoKey = null;

    /** @var array<string,mixed>|null The style of its guides (retours d'essai du 10/11), or the defaults. */
    #[ORM\Column(name: 'guide_theme', type: Types::JSON, nullable: true)]
    private ?array $guideTheme = null;

    /** @var array<string,mixed>|null The colour and the welcome of its space (lot 6, palier 7, PR 5), or none. */
    #[ORM\Column(name: 'appearance', type: Types::JSON, nullable: true)]
    private ?array $appearance = null;

    /** @var array<string,mixed>|null Full Brand Kit (sources, logos, colors, fonts, assets, voice, tones, custom rules). */
    #[ORM\Column(name: 'brand_kit', type: Types::JSON, nullable: true)]
    private ?array $brandKit = null;

    /**
     * The film styles this company made with the film studio (film-studio/), by slug: `name`, `base` (the library
     * style it came from, or none), `asset` (its demo film), `poster` (a storage key), and `kept` once its creator
     * kept it: only a kept style is offered in the gallery and to the chat.
     *
     * @var array<string,array<string,mixed>>|null
     */
    #[ORM\Column(name: 'film_styles', type: Types::JSON, nullable: true)]
    private ?array $filmStyles = null;

    /** Whether its creators see who asked the questions the assistant could not answer (lot 7, PR 3). */
    #[ORM\Column(name: 'assistant_show_names', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $assistantShowNames = false;

    /** The credits one work of the agent may take here. Empty: what the platform says (Ai\Application\AgentLimits). */
    #[ORM\Column(name: 'agent_budget', type: Types::INTEGER, nullable: true)]
    private ?int $agentBudget = null;

    /** Since when no agent works in this company: its emergency stop. */
    #[ORM\Column(name: 'agent_stopped_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $agentStoppedAt = null;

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

    /**
     * Everyone but the owner. A departure keeps its row, revoked (C2).
     *
     * @var Collection<int,WorkspaceMembershipEntity>
     */
    #[ORM\OneToMany(targetEntity: WorkspaceMembershipEntity::class, mappedBy: 'workspace', cascade: ['persist', 'remove'])]
    private Collection $memberships;

    /** @var Collection<int,TeamEntity> */
    #[ORM\OneToMany(targetEntity: TeamEntity::class, mappedBy: 'workspace', orphanRemoval: true, cascade: ['persist', 'remove'])]
    private Collection $teams;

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
    ) {
        $this->id = new Id();
        $this->name = $name;
        $this->kind = $kind;
        $this->createdAt = new DateTimeImmutable();
        $this->owner = $user;
        $this->memberships = new ArrayCollection();
        $this->teams = new ArrayCollection();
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

    public function isAutoPiiBlur(): bool
    {
        return $this->autoPiiBlur;
    }

    public function setAutoPiiBlur(bool $enabled): self
    {
        $this->autoPiiBlur = $enabled;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getCopilotAllowedDomains(): array
    {
        if (!is_array($this->copilotAllowedDomains)) {
            return [];
        }

        return array_values(array_filter(
            $this->copilotAllowedDomains,
            static fn ($d): bool => is_string($d) && trim($d) !== '',
        ));
    }

    /**
     * @param list<string> $domains
     */
    public function setCopilotAllowedDomains(array $domains): self
    {
        $this->copilotAllowedDomains = $domains === [] ? null : array_values($domains);

        return $this;
    }

    public function isCopilotDesktopVisualOptIn(): bool
    {
        return $this->copilotDesktopVisualOptIn;
    }

    public function setCopilotDesktopVisualOptIn(bool $enabled): self
    {
        $this->copilotDesktopVisualOptIn = $enabled;

        return $this;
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
        foreach ($this->owner->getOwnedWorkspaces() as $ws) {
            if ($ws->isOnFreePlan && !$ws->getId()->equals($this->id)) {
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

    public function getLogoKey(): ?string
    {
        return $this->logoKey;
    }

    public function setLogoKey(?string $key): void
    {
        $this->logoKey = $key;
    }

    /** @return array<string,mixed>|null */
    public function getGuideTheme(): ?array
    {
        return $this->guideTheme;
    }

    /** @param array<string,mixed> $theme */
    public function setGuideTheme(array $theme): void
    {
        $this->guideTheme = $theme;
    }

    /** @return array<string,mixed>|null */
    public function getBrandKit(): ?array
    {
        return $this->brandKit;
    }

    /** @param array<string,mixed>|null $kit */
    public function setBrandKit(?array $kit): void
    {
        $this->brandKit = $kit;
    }

    /** @return array<string,array<string,mixed>> */
    public function getFilmStyles(): array
    {
        return $this->filmStyles ?? [];
    }

    /** @param array<string,array<string,mixed>> $styles */
    public function setFilmStyles(array $styles): void
    {
        $this->filmStyles = $styles === [] ? null : $styles;
    }

    /**
     * The colour of its space and the word that welcomes its members, each null when not set.
     *
     * @return array{accent: ?string, welcome: ?string}
     */
    public function getAppearance(): array
    {
        $accent = $this->appearance['accent'] ?? null;
        $welcome = $this->appearance['welcome'] ?? null;

        return [
            'accent' => is_string($accent) && preg_match('/\A#[0-9a-f]{6}\z/', $accent) === 1 ? $accent : null,
            'welcome' => is_string($welcome) && $welcome !== '' ? $welcome : null,
        ];
    }

    /**
     * A colour as #rrggbb, a welcome of 500 characters at most; empty or null, none.
     *
     * @throws \InvalidArgumentException
     */
    public function setAppearance(mixed $accent, mixed $welcome): void
    {
        $accent = is_string($accent) ? strtolower(trim($accent)) : $accent;
        if ($accent !== null && $accent !== '' && (!is_string($accent) || preg_match('/\A#[0-9a-f]{6}\z/', $accent) !== 1)) {
            throw new \InvalidArgumentException('Choose the colour as #RRGGBB.');
        }
        if ($welcome !== null && !is_string($welcome)) {
            throw new \InvalidArgumentException('The welcome is a text.');
        }
        $welcome = trim((string) preg_replace("/\n{3,}/", "\n\n", str_replace("\r", '', (string) $welcome)));
        if (mb_strlen($welcome) > 500) {
            throw new \InvalidArgumentException('Write the welcome in 500 characters at most.');
        }
        $this->appearance = ['accent' => $accent === '' ? null : $accent, 'welcome' => $welcome === '' ? null : $welcome]
            + array_intersect_key($this->appearance ?? [], ['captions' => true, 'webinar_defaults' => true]);
    }

    /**
     * The style of the subtitles of its videos, as Agent\Application\Captions reads it: only the fields chosen.
     *
     * @return array<string,string|bool>
     */
    public function getCaptions(): array
    {
        $captions = $this->appearance['captions'] ?? [];

        return is_array($captions) ? $captions : [];
    }

    /** @param array<string,string|bool> $captions checked by Agent\Application\Captions::read */
    public function setCaptions(array $captions): void
    {
        $this->appearance = ['captions' => $captions] + ($this->appearance ?? []);
    }

    /**
     * Default settings pre-filled on every new webinar created by this company (voice, duration,
     * timezone, brand presenter instructions and default CTA).
     *
     * @return array{voice:?string,duration_min:?int,timezone:?string,presenter_instructions:?string,cta_label:?string,cta_url:?string}
     */
    public function getWebinarDefaults(): array
    {
        $raw = $this->appearance['webinar_defaults'] ?? [];
        $raw = is_array($raw) ? $raw : [];

        return [
            'voice' => is_string($raw['voice'] ?? null) && $raw['voice'] !== '' ? $raw['voice'] : null,
            'duration_min' => isset($raw['duration_min']) && is_numeric($raw['duration_min']) ? (int) $raw['duration_min'] : null,
            'timezone' => is_string($raw['timezone'] ?? null) && $raw['timezone'] !== '' ? $raw['timezone'] : null,
            'presenter_instructions' => is_string($raw['presenter_instructions'] ?? null) && $raw['presenter_instructions'] !== '' ? $raw['presenter_instructions'] : null,
            'cta_label' => is_string($raw['cta_label'] ?? null) && $raw['cta_label'] !== '' ? $raw['cta_label'] : null,
            'cta_url' => is_string($raw['cta_url'] ?? null) && $raw['cta_url'] !== '' ? $raw['cta_url'] : null,
        ];
    }

    /**
     * @param array<string,mixed> $input
     * @throws \InvalidArgumentException
     */
    public function setWebinarDefaults(array $input): void
    {
        $voice = is_string($input['voice'] ?? null) ? strtolower(trim($input['voice'])) : '';
        if ($voice !== '' && !in_array($voice, ['brise', 'sillage', 'marin', 'cedar'], true)) {
            throw new \InvalidArgumentException('Choisissez une voix IA valide (brise, sillage, marin ou cedar).');
        }
        $duration = null;
        if (isset($input['duration_min']) && $input['duration_min'] !== '' && $input['duration_min'] !== null) {
            if (!is_numeric($input['duration_min']) || (int) $input['duration_min'] < 5 || (int) $input['duration_min'] > 60) {
                throw new \InvalidArgumentException('La durée par défaut doit être comprise entre 5 et 60 minutes.');
            }
            $duration = (int) $input['duration_min'];
        }
        $timezone = is_string($input['timezone'] ?? null) ? trim($input['timezone']) : '';
        if ($timezone !== '') {
            try {
                new \DateTimeZone($timezone);
            } catch (\Throwable) {
                throw new \InvalidArgumentException('Fuseau horaire invalide.');
            }
        }
        $instructions = is_string($input['presenter_instructions'] ?? null) ? trim($input['presenter_instructions']) : '';
        if (mb_strlen($instructions) > 4000) {
            throw new \InvalidArgumentException('Les consignes présentateur ne doivent pas dépasser 4 000 caractères.');
        }
        $ctaLabel = is_string($input['cta_label'] ?? null) ? mb_substr(trim($input['cta_label']), 0, 80) : '';
        $ctaUrl = is_string($input['cta_url'] ?? null) ? trim($input['cta_url']) : '';
        if ($ctaUrl !== '' && !preg_match('#\Ahttps?://#i', $ctaUrl) && !str_starts_with($ctaUrl, '/')) {
            throw new \InvalidArgumentException('Le lien CTA par défaut doit commencer par https://, http:// ou /.');
        }

        $clean = array_filter([
            'voice' => $voice !== '' ? $voice : null,
            'duration_min' => $duration,
            'timezone' => $timezone !== '' ? $timezone : null,
            'presenter_instructions' => $instructions !== '' ? $instructions : null,
            'cta_label' => $ctaLabel !== '' ? $ctaLabel : null,
            'cta_url' => $ctaUrl !== '' ? mb_substr($ctaUrl, 0, 500) : null,
        ], static fn(mixed $v): bool => $v !== null);

        $this->appearance = ['webinar_defaults' => $clean] + ($this->appearance ?? []);
    }

    public function showsAssistantNames(): bool
    {
        return $this->assistantShowNames;
    }

    public function showAssistantNames(bool $show): void
    {
        $this->assistantShowNames = $show;
    }

    public function getAgentBudget(): ?int
    {
        return $this->agentBudget;
    }

    public function setAgentBudget(?int $credits): void
    {
        $this->agentBudget = $credits;
    }

    public function getAgentStoppedAt(): ?DateTimeInterface
    {
        return $this->agentStoppedAt;
    }

    /** Kept as it was when it is already stopped. */
    public function stopAgents(bool $stop): void
    {
        $this->agentStoppedAt = $stop ? $this->agentStoppedAt ?? new DateTimeImmutable() : null;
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
        if ($owner instanceof UserEntity) {
            $owner = $owner->getId();
        }

        if ($owner->equals($this->owner->getId())) {
            return $this;
        }

        // Ownership only goes to someone already in the workspace.
        $membership = $this->activeMembership($owner) ?? throw new WorkspaceUserNotFoundException($owner);
        $membership->revoke();

        $this->addUser($this->owner, WorkspaceMembershipRole::ADMIN);
        $this->owner = $membership->getUser();

        return $this;
    }

    /**
     * @return Traversable<UserEntity>
     * @throws Exception
     */
    public function getUsers(): Traversable
    {
        foreach ($this->memberships as $membership) {
            if ($membership->isActive()) {
                yield $membership->getUser();
            }
        }
    }

    public function addUser(
        UserEntity $user,
        WorkspaceMembershipRole $role = WorkspaceMembershipRole::LEARNER,
    ): self {
        foreach ($this->memberships as $membership) {
            if ($membership->getUser()->getId()->equals($user->getId())) {
                $membership->synchronizeRole($role);
                return $this;
            }
        }

        $this->memberships->add(new WorkspaceMembershipEntity($this, $user, $role));
        return $this;
    }

    public function roleOf(UserEntity|Id $user): ?WorkspaceMembershipRole
    {
        $userId = $user instanceof UserEntity ? $user->getId() : $user;

        return $this->owner->getId()->equals($userId)
            ? WorkspaceMembershipRole::OWNER
            : $this->activeMembership($userId)?->getRole();
    }

    /**
     * @throws WorkspaceUserNotFoundException
     */
    public function changeRole(Id $userId, WorkspaceMembershipRole $role): self
    {
        $membership = $this->activeMembership($userId) ?? throw new WorkspaceUserNotFoundException($userId);
        // Another type of seat: one must be free.
        if ($membership->getRole()->takesCreatorSeat() !== $role->takesCreatorSeat() && !$this->hasSeatFor($role, 1)) {
            throw $this->seatsExhausted($role);
        }
        $membership->synchronizeRole($role);

        return $this;
    }

    private function activeMembership(Id $userId): ?WorkspaceMembershipEntity
    {
        foreach ($this->memberships as $membership) {
            if ($membership->isActive() && $membership->getUser()->getId()->equals($userId)) {
                return $membership;
            }
        }

        return null;
    }

    public function hasUser(UserEntity|Id $user): bool
    {
        return $this->roleOf($user) !== null;
    }

    /**
     * The owner or an active member.
     *
     * @throws WorkspaceUserNotFoundException
     */
    public function getMember(Id $userId): UserEntity
    {
        if ($this->owner->getId()->equals($userId)) {
            return $this->owner;
        }

        $membership = $this->activeMembership($userId) ?? throw new WorkspaceUserNotFoundException($userId);

        return $membership->getUser();
    }

    /** @return Traversable<TeamEntity> */
    public function getTeams(): Traversable
    {
        return $this->teams->getIterator();
    }

    /**
     * The teams this person leads (lot 6, palier 7, PR 4).
     *
     * @return list<TeamEntity>
     */
    public function teamsLedBy(Id $userId): array
    {
        $led = [];
        foreach ($this->teams as $team) {
            if ($team->isLedBy($userId)) {
                $led[] = $team;
            }
        }

        return $led;
    }

    public function getTeam(Id $id): ?TeamEntity
    {
        foreach ($this->teams as $team) {
            if ($team->getId()->equals($id)) {
                return $team;
            }
        }

        return null;
    }

    public function hasTeamNamed(Name $name, ?TeamEntity $except = null): bool
    {
        foreach ($this->teams as $team) {
            if ($team !== $except && mb_strtolower($team->getName()->value) === mb_strtolower($name->value)) {
                return true;
            }
        }

        return false;
    }

    public function addTeam(Name $name): TeamEntity
    {
        $team = new TeamEntity($this, $name);
        $this->teams->add($team);

        return $team;
    }

    public function removeTeam(TeamEntity $team): void
    {
        $this->teams->removeElement($team);
    }

    /**
     * @throws WorkspaceUserNotFoundException
     * @throws Exception
     */
    public function removeUser(UserEntity|Id $user): self
    {
        $userId = $user instanceof UserEntity ? $user->getId() : $user;
        $membership = $this->activeMembership($userId) ?? throw new WorkspaceUserNotFoundException($userId);
        $user = $membership->getUser();

        $membership->revoke();

        foreach ($this->teams as $team) {
            $team->removeUser($userId);
        }

        if ($user->getCurrentWorkspace() === $this) {
            foreach ($user->getOwnedWorkspaces() as $ownedWorkspace) {
                $user->setCurrentWorkspace($ownedWorkspace);
                break;
            }
        }

        return $this;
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
    public function invite(
        Email $email,
        WorkspaceMembershipRole $role = WorkspaceMembershipRole::LEARNER,
    ): WorkspaceInvitationEntity {
        // Stored in lower case: an address is compared without its case.
        $email = new Email(mb_strtolower($email->value));

        if (self::isSameEmail($this->owner, $email->value)) {
            throw new MemberAlreadyJoinedException($email);
        }

        // Check if member is already in workspace
        foreach ($this->getUsers() as $user) {
            if (self::isSameEmail($user, $email->value)) {
                throw new MemberAlreadyJoinedException($email);
            }
        }

        foreach ($this->invitations as $invitation) {
            if ($invitation->getEmail()->value === $email->value) {
                $moves = $invitation->isExpired() || $invitation->getRole()->takesCreatorSeat() !== $role->takesCreatorSeat();
                if ($moves && !$this->hasSeatFor($role, 1)) {
                    throw $this->seatsExhausted($role);
                }
                $invitation->renew($role);
                return $invitation;
            }
        }

        $pending = 0;
        foreach ($this->invitations as $invitation) {
            $pending += $invitation->isExpired() ? 0 : 1;
        }

        if (!$this->hasRoomFor($pending + 1)) {
            throw new MemberCapExceededException();
        }
        if (!$this->hasSeatFor($role, 1)) {
            throw $this->seatsExhausted($role);
        }

        $invitation = new WorkspaceInvitationEntity($this, $email, $role);
        $this->invitations->add($invitation);

        return $invitation;
    }

    /** Whether SSO/SCIM provisioning has room and a paid seat for one additional member with `$role`. */
    public function canProvisionSeat(WorkspaceMembershipRole $role): bool
    {
        return $this->hasRoomFor(1) && $this->hasSeatFor($role, 1);
    }

    /** No right, no new member: the cap of a lapsed plan is zero, not unlimited. */
    private function hasRoomFor(int $newMembers): bool
    {
        $subscription = $this->getEntitledSubscription();
        if ($subscription === null) {
            return false;
        }

        $cap = $subscription->getPlan()->getMemberCap()->value;

        return $cap === null || iterator_count($this->getUsers()) + $newMembers <= $cap;
    }

    /**
     * The seats of a type in use: the owner among the creators, the active
     * members, and the invitations still pending, which keep their seat.
     */
    public function seatsTaken(bool $creator): int
    {
        $taken = $creator ? 1 : 0;
        foreach ($this->memberships as $membership) {
            $taken += $membership->isActive() && $membership->getRole()->takesCreatorSeat() === $creator ? 1 : 0;
        }
        foreach ($this->invitations as $invitation) {
            $taken += !$invitation->isExpired() && $invitation->getRole()->takesCreatorSeat() === $creator ? 1 : 0;
        }

        return $taken;
    }

    /** Room for one more active member of a role, as an invitation asks: under the member cap, within the seats bought (SSO, SCIM). */
    public function hasRoomForMember(WorkspaceMembershipRole $role): bool
    {
        return $this->hasRoomFor(1) && $this->hasSeatFor($role, 1);
    }

    /**
     * The domains of the verified e-mails of the owner and of the active admins: those the company proves it owns.
     *
     * @return list<string>
     */
    public function verifiedManagerDomains(): array
    {
        $managers = [$this->owner];
        foreach ($this->memberships as $membership) {
            if ($membership->isActive() && $membership->getRole()->canManage()) {
                $managers[] = $membership->getUser();
            }
        }

        $domains = [];
        foreach ($managers as $user) {
            $email = $user->hasVerifiedContactEmail() ? mb_strtolower((string) $user->getEmail()?->value) : '';
            if (str_contains($email, '@')) {
                $domains[] = substr($email, strrpos($email, '@') + 1);
            }
        }

        return array_values(array_unique($domains));
    }

    private function seatsExhausted(WorkspaceMembershipRole $role): SeatsExhaustedException
    {
        $creator = $role->takesCreatorSeat();
        $cap = $creator ? $this->getEntitledSubscription()?->getPlan()->getCreatorCap() : null;

        return new SeatsExhaustedException($creator, $cap !== null && $this->seatsTaken(true) >= $cap);
    }

    /** Room for more people of a role among the seats bought. A plan not bought by the seat has only its own limit of creators. */
    private function hasSeatFor(WorkspaceMembershipRole $role, int $more): bool
    {
        $subscription = $this->getEntitledSubscription();
        $seats = $subscription?->seatsOf($role->takesCreatorSeat())
            ?? ($role->takesCreatorSeat() ? $subscription?->getPlan()->getCreatorCap() : null);

        return $seats === null || $this->seatsTaken($role->takesCreatorSeat()) + $more <= $seats;
    }

    private static function isSameEmail(UserEntity $user, string $email): bool
    {
        return mb_strtolower((string) $user->getEmail()?->value) === mb_strtolower($email);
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
     * @throws MemberCapExceededException
     */
    public function acceptInvitation(
        WorkspaceInvitationEntity $invitation,
        UserEntity $user
    ): self {
        if ($invitation->isExpired()) {
            throw new InvitationNotFoundException($invitation->getId());
        }

        if (!self::isSameEmail($user, $invitation->getEmail()->value)) {
            throw new InvitationEmailMismatchException($invitation->getEmail()->value, false);
        }

        if (!$user->hasVerifiedContactEmail()) {
            throw new InvitationEmailMismatchException($invitation->getEmail()->value, true);
        }

        // The plan may have shrunk, or other invitations been accepted, since
        // this one was sent. Someone already in only uses up the invitation.
        if (!$this->hasUser($user)) {
            if (!$this->hasRoomFor(1)) {
                throw new MemberCapExceededException();
            }
            // The invitation already holds its seat: it moves to the member.
            if (!$this->hasSeatFor($invitation->getRole(), 0)) {
                throw $this->seatsExhausted($invitation->getRole());
            }

            $this->addUser($user, $invitation->getRole());
        }

        $this->invitations->removeElement($invitation);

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
        $this->isOnFreePlan = $sub->getPlan()->getPrice()->value == 0;

        if ($sub->getTrialPeriodDays()->value > 0) {
            $this->isTrialed = true;
        }

        return $this;
    }

    public function removeSubscription(): self
    {
        $this->subscription = null;
        $this->isOnFreePlan = false;
        return $this;
    }

    public function getSubscription(): ?SubscriptionEntity
    {
        return $this->subscription;
    }

    /** The subscription that gives rights right now, if any. */
    public function getEntitledSubscription(): ?SubscriptionEntity
    {
        return $this->subscription?->isEntitled() ? $this->subscription : null;
    }

    /**
     * @return Traversable<OrderEntity>
     */
    public function getOrders(): Traversable
    {
        return $this->orders->getIterator();
    }
}
