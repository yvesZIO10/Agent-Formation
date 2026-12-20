<?php

declare(strict_types=1);

namespace User\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Exception;
use Ramsey\Uuid\Uuid;
use Shared\Domain\Exceptions\InvalidValueException;
use Shared\Domain\ValueObjects\CityName;
use Shared\Domain\ValueObjects\CountryCode;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\Ip;
use Traversable;
use User\Domain\Exceptions\InvalidPasswordException;
use User\Domain\Exceptions\InvalidTokenException;
use User\Domain\Exceptions\ContactEmailUnavailableException;
use User\Domain\ValueObjects\AccountOrigin;
use User\Domain\ValueObjects\ApiKey;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\EmailVerificationToken;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\IsEmailVerified;
use User\Domain\ValueObjects\Language;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Password;
use User\Domain\ValueObjects\PasswordHash;
use User\Domain\ValueObjects\RecoveryToken;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;
use User\Domain\ValueObjects\WorkspaceCap;
use User\Domain\Exceptions\OwnedWorkspaceCapException;
use User\Domain\ValueObjects\PhoneNumber;
use User\Domain\ValueObjects\Preferences;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;
use Workspace\Domain\ValueObjects\Name;
use Workspace\Domain\ValueObjects\WorkspaceKind;

#[ORM\Entity]
#[ORM\Table(name: 'user')]
#[ORM\Index(columns: ['first_name'])]
#[ORM\Index(columns: ['last_name'])]
#[ORM\HasLifecycleCallbacks]
class UserEntity
{
    /** Number of seconds after which a user is considered offline */
    public const ONLINE_THRESHOLD = 300; // 5 minutes
    private const RECOVERY_TOKEN_TTL = 1800; // 30 minutes

    /** A unique numeric identifier of the entity. */
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::SMALLINT, enumType: Role::class, name: 'role')]
    private Role $role;

    /** The email of the user entity */
    #[ORM\Embedded(class: Email::class, columnPrefix: false)]
    private ?Email $email = null;

    #[ORM\Column(
        type: Types::STRING,
        enumType: AccountOrigin::class,
        name: 'account_origin',
        options: ['default' => 'local'],
    )]
    private AccountOrigin $accountOrigin;

    /** Not mapped: the per-process decoy of verifyPassword() (C2-19). */
    private static ?string $decoyHash = null;

    /** Password hash of the user */
    #[ORM\Embedded(class: PasswordHash::class, columnPrefix: false)]
    private PasswordHash $passwordHash;

    /** First name of the user entity */
    #[ORM\Embedded(class: FirstName::class, columnPrefix: false)]
    private FirstName $firstName;

    /** Last name of the user entity */
    #[ORM\Embedded(class: LastName::class, columnPrefix: false)]
    private LastName $lastName;

    /** Phone number of the user */
    #[ORM\Embedded(class: PhoneNumber::class, columnPrefix: false)]
    private PhoneNumber $phoneNumber;

    /** Language of the user */
    #[ORM\Embedded(class: Language::class, columnPrefix: false)]
    private Language $language;

    #[ORM\Embedded(class: ApiKey::class, columnPrefix: false)]
    private ApiKey $apiKey;

    #[ORM\Embedded(class: Ip::class, columnPrefix: false)]
    private Ip $ip;

    #[ORM\Column(type: Types::STRING, enumType: CountryCode::class, name: 'country_code', nullable: true)]
    private ?CountryCode $countryCode = null;

    #[ORM\Embedded(class: CityName::class, columnPrefix: false)]
    private CityName $cityName;

    /** Creation date and time of the entity */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    /** The date and time when the entity was last modified. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    /** The date and time when the entity was last modified. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'last_seen_at', nullable: true)]
    private ?DateTimeInterface $lastSeenAt = null;

    #[ORM\Column(type: Types::SMALLINT, enumType: Status::class, name: 'status')]
    private Status $status;

    #[ORM\Embedded(class: RecoveryToken::class, columnPrefix: false)]
    private RecoveryToken $recoveryToken;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'recovery_token_expires_at', nullable: true)]
    private ?DateTimeImmutable $recoveryTokenExpiresAt = null;

    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, name: 'lock_version', options: ['default' => 1])]
    private int $lockVersion = 1;

    #[ORM\Column(type: Types::INTEGER, name: 'session_version', options: ['default' => 1])]
    private int $sessionVersion = 1;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'erased_at', nullable: true)]
    private ?DateTimeImmutable $erasedAt = null;

    #[ORM\Embedded(class: IsEmailVerified::class, columnPrefix: false)]
    private IsEmailVerified $isEmailVerified;

    #[ORM\Embedded(class: EmailVerificationToken::class, columnPrefix: false)]
    private EmailVerificationToken $emailVerificationToken;

    #[ORM\Embedded(class: WorkspaceCap::class, columnPrefix: false)]
    private WorkspaceCap $workspaceCap;

    /** @var Collection<int,WorkspaceMembershipEntity> */
    #[ORM\OneToMany(targetEntity: WorkspaceMembershipEntity::class, mappedBy: 'user')]
    private Collection $memberships;

    /**
     * EXTRA_LAZY because postLoad() counts this collection on every hydrated
     * user. Without it, Doctrine answers count() by loading every owned
     * workspace — one full SELECT per user, on every authenticated request,
     * for a number the row itself could have provided.
     *
     * @var Collection<int,WorkspaceEntity>
     */
    #[ORM\OneToMany(
        targetEntity: WorkspaceEntity::class,
        mappedBy: 'owner',
        cascade: ['persist', 'remove'],
        fetch: 'EXTRA_LAZY',
    )]
    private Collection $ownedWorkspaces;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'current_workspace_id', nullable: true, onDelete: 'SET NULL')]
    private ?WorkspaceEntity $currentWorkspace = null;

    /** @var array<string,mixed>|null */
    #[ORM\Column(type: Types::JSON, name: "preferences", nullable: true)]
    private ?array $preferences = null;

    /**
     * Deliberately not mapped.
     *
     * The value object used to be cached in the mapped field itself. Doctrine
     * snapshots the hydrated array on load, so the first read of a preference
     * swapped that array for an object and every later change computation saw a
     * difference — dirtying the user on every authenticated request. Because the
     * user is versioned, two parallel requests then raced for the same
     * lock_version and the loser was emitted as a 500.
     */
    private ?Preferences $preferencesCache = null;

    public function __construct(
        ?Email $email,
        FirstName $firstName,
        LastName $lastName,
        AccountOrigin $accountOrigin = AccountOrigin::LOCAL,
    ) {
        $this->id = new Id();
        $this->role = Role::USER;
        $this->email = $email;
        $this->accountOrigin = $accountOrigin;
        $this->passwordHash = new PasswordHash();
        $this->firstName = $firstName;
        $this->lastName = $lastName;
        $this->phoneNumber = new PhoneNumber();
        $this->language = new Language();
        $this->apiKey = new ApiKey();
        $this->ip = new Ip();
        $this->cityName = new CityName();
        $this->createdAt = new DateTimeImmutable();
        $this->status = Status::ACTIVE;
        $this->recoveryToken = new RecoveryToken();

        $this->isEmailVerified = new IsEmailVerified();
        $this->emailVerificationToken = new EmailVerificationToken(Uuid::uuid4()->toString());
        $this->workspaceCap = new WorkspaceCap(0);

        $this->memberships = new ArrayCollection();
        $this->ownedWorkspaces = new ArrayCollection();

        if ($this->accountOrigin === AccountOrigin::LOCAL) {
            $this->createDefaultWorkspace();
        }
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getRole(): Role
    {
        return $this->role;
    }

    public function isAdmin(): bool
    {
        return $this->role === Role::ADMIN;
    }

    public function setRole(Role $role): self
    {
        $this->role = $role;
        return $this;
    }

    public function getEmail(): ?Email
    {
        return $this->email;
    }

    public function requireContactEmail(): Email
    {
        if ($this->email === null) {
            throw new ContactEmailUnavailableException();
        }

        return $this->email;
    }

    public function requireVerifiedContactEmail(): Email
    {
        if (!$this->hasVerifiedContactEmail()) {
            throw new ContactEmailUnavailableException();
        }

        return $this->email;
    }

    public function hasVerifiedContactEmail(): bool
    {
        return $this->email !== null && $this->isEmailVerified->value;
    }

    public function getAccountOrigin(): AccountOrigin
    {
        return $this->accountOrigin;
    }

    public function getFirstName(): FirstName
    {
        return $this->firstName;
    }

    public function setFirstName(FirstName $firstName): self
    {
        $this->firstName = $firstName;
        return $this;
    }

    public function getLastName(): LastName
    {
        return $this->lastName;
    }

    public function setLastName(LastName $lastName): self
    {
        $this->lastName = $lastName;
        return $this;
    }

    public function getPhoneNumber(): PhoneNumber
    {
        return $this->phoneNumber;
    }

    public function setPhoneNumber(PhoneNumber $phoneNumber): self
    {
        $this->phoneNumber = $phoneNumber;
        return $this;
    }

    public function getLanguage(): Language
    {
        return $this->language;
    }

    public function setLanguage(Language $language): self
    {
        $this->language = $language;
        return $this;
    }

    public function getApiKey(): ApiKey
    {
        return $this->apiKey;
    }

    public function generateApiKey(): void
    {
        $this->apiKey = new ApiKey();
    }

    /**
     * Drops the API key without issuing a replacement. Any client using it
     * stops authenticating immediately.
     */
    public function revokeApiKey(): void
    {
        $this->apiKey = ApiKey::revoked();
    }

    public function getIp(): Ip
    {
        return $this->ip;
    }

    public function setIp(Ip $ip): self
    {
        $this->ip = $ip;
        return $this;
    }

    public function getCountryCode(): ?CountryCode
    {
        return $this->countryCode;
    }

    public function setCountryCode(?CountryCode $countryCode): self
    {
        $this->countryCode = $countryCode;
        return $this;
    }

    public function getCityName(): CityName
    {
        return $this->cityName;
    }

    public function setCityName(CityName $cityName): self
    {
        $this->cityName = $cityName;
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

    public function getLastSeenAt(): ?DateTimeInterface
    {
        return $this->lastSeenAt;
    }

    public function getPreferences(): Preferences
    {
        // Reads must never touch the mapped field: `new Preferences()` fills in
        // defaults, so writing the normalised array back would itself register
        // as a change on rows that predate any of those keys.
        return $this->preferencesCache ??= new Preferences($this->preferences);
    }

    public function setPreferences(array|Preferences $preferences): self
    {
        if (is_array($preferences)) {
            $preferences = new Preferences($preferences);
        }

        $merged = $this->getPreferences()->mergeWith($preferences);

        $this->preferencesCache = $merged;
        $this->preferences = $merged->jsonSerialize();

        return $this;
    }

    /**
     * Check if the user is online (last seen within the last 5 minutes)
     *
     * @return bool
     */
    public function isOnline(): bool
    {
        return
            $this->status === Status::ACTIVE
            && $this->lastSeenAt
            && $this->lastSeenAt->getTimestamp() >= time() - self::ONLINE_THRESHOLD;
    }

    /**
     * Update the last seen at timestamp
     *
     * @return UserEntity
     */
    public function touch(): self
    {
        $this->lastSeenAt = new DateTime();
        return $this;
    }

    public function getStatus(): Status
    {
        return $this->status;
    }

    public function setStatus(Status $status): self
    {
        if ($status === Status::ONLINE || $status === Status::AWAY) {
            $status = Status::ACTIVE;
        }

        $this->status = $status;
        return $this;
    }

    public function getRecoveryToken(): RecoveryToken
    {
        return $this->recoveryToken;
    }

    public function generateRecoveryToken(
        ?DateTimeImmutable $now = null
    ): RecoveryToken {
        $now ??= new DateTimeImmutable();
        $plaintext = new RecoveryToken(rtrim(strtr(
            base64_encode(random_bytes(32)),
            '+/',
            '-_'
        ), '='));

        $this->recoveryToken = RecoveryToken::digest($plaintext);
        $this->recoveryTokenExpiresAt = $now->modify(
            '+' . self::RECOVERY_TOKEN_TTL . ' seconds'
        );

        return $plaintext;
    }

    public function validateRecoveryToken(
        RecoveryToken $token,
        ?DateTimeImmutable $now = null
    ): true {
        $now ??= new DateTimeImmutable();

        if (
            $this->recoveryTokenExpiresAt === null
            || $this->recoveryTokenExpiresAt <= $now
            || !$this->recoveryToken->matches($token)
        ) {
            throw new InvalidTokenException($this, $token);
        }

        return true;
    }

    /**
     * Trades the token of an e-mailed recovery link for a fresh one with the
     * same deadline, so the link works once: a copy of the URL left in a log
     * or a browser history is dead after the first visit.
     *
     * @throws InvalidTokenException
     */
    public function exchangeRecoveryToken(
        RecoveryToken $token,
        ?DateTimeImmutable $now = null
    ): RecoveryToken {
        $this->validateRecoveryToken($token, $now);
        $expiresAt = $this->recoveryTokenExpiresAt;
        $fresh = $this->generateRecoveryToken($now);
        $this->recoveryTokenExpiresAt = $expiresAt;

        return $fresh;
    }

    public function getRecoveryTokenExpiresAt(): ?DateTimeImmutable
    {
        return $this->recoveryTokenExpiresAt;
    }

    public function getSessionVersion(): int
    {
        return $this->sessionVersion;
    }

    public function getLockVersion(): int
    {
        return $this->lockVersion;
    }

    public function getErasedAt(): ?DateTimeImmutable
    {
        return $this->erasedAt;
    }

    /**
     * Invalidates every browser session issued before this change, and the API
     * key: a key made with a stolen session must not outlive a logout, a new
     * password or a reset.
     */
    public function revokeSessions(): self
    {
        $this->sessionVersion++;
        $this->revokeApiKey();
        return $this;
    }

    public function isEmailVerified(): IsEmailVerified
    {
        return $this->isEmailVerified;
    }

    public function verifyEmail(EmailVerificationToken $token): void
    {
        if ($this->emailVerificationToken->value !== $token->value) {
            throw new InvalidTokenException($this, $token);
        }

        $this->isEmailVerified = new IsEmailVerified(true);
        $this->emailVerificationToken = new EmailVerificationToken();
    }

    public function getEmailVerificationToken(): EmailVerificationToken
    {
        return $this->emailVerificationToken;
    }

    public function unverifyEmail(): void
    {
        $this->isEmailVerified = new IsEmailVerified(false);
        $this->emailVerificationToken = new EmailVerificationToken(
            Uuid::uuid4()->toString()
        );
    }

    public function getWorkspaceCap(): WorkspaceCap
    {
        return $this->workspaceCap;
    }

    public function setWorkspaceCap(WorkspaceCap $workspaceCap): self
    {
        $this->workspaceCap = $workspaceCap;
        return $this;
    }

    /**
     * Password is required to change the email
     *
     * @param Email $email
     * @param Password $password
     * @return UserEntity
     * @throws InvalidPasswordException
     */
    public function updateEmail(Email $email, Password $password): self
    {
        $this->verifyPassword($password);

        $this->email = $email;
        $this->isEmailVerified = new IsEmailVerified(false);
        $this->emailVerificationToken = new EmailVerificationToken(
            Uuid::uuid4()->toString()
        );
        // A recovery link sent to the previous address must not outlive it.
        $this->dropRecoveryToken();

        return $this;
    }

    /**
     * Current password is required to change the password
     *
     * @param Password $currentPassword
     * @param Password $password
     * @return UserEntity
     * @throws InvalidPasswordException
     */
    public function updatePassword(
        Password $currentPassword,
        Password $password
    ): self {
        $this->verifyPassword($currentPassword);

        if ($currentPassword->value === $password->value) {
            throw new InvalidPasswordException(
                $this,
                $password,
                InvalidPasswordException::TYPE_SAME_AS_OLD
            );
        }

        $this->setPassword($password);
        $this->revokeSessions();
        $this->dropRecoveryToken();
        return $this;
    }

    public function resetPassword(
        RecoveryToken $token,
        Password $password
    ): self {
        // Validate the recovery token
        $this->validateRecoveryToken($token);

        // Set the new password
        $this->setPassword($password);
        $this->revokeSessions();
        $this->dropRecoveryToken();

        return $this;
    }

    private function dropRecoveryToken(): void
    {
        $this->recoveryToken = new RecoveryToken();
        $this->recoveryTokenExpiresAt = null;
    }

    /**
     * @param Password $password
     * @return bool
     * @throws InvalidPasswordException
     */
    public function verifyPassword(Password $password): bool
    {
        if (!$this->passwordHash->value) {
            // An account without a password (identity provider only) pays
            // the same comparison as any other, so the answer time does not
            // tell which accounts have one (C2-19).
            password_verify((string) $password->value, self::decoyHash());

            throw new InvalidPasswordException(
                $this,
                $password,
                InvalidPasswordException::TYPE_INCORRECT
            );
        }

        if (!password_verify((string) $password->value, $this->passwordHash->value)) {
            throw new InvalidPasswordException(
                $this,
                $password,
                InvalidPasswordException::TYPE_INCORRECT
            );
        }

        // A hash made with an older cost or algorithm is upgraded while the
        // clear password is at hand.
        if (password_needs_rehash($this->passwordHash->value, PASSWORD_DEFAULT)) {
            $this->passwordHash = new PasswordHash(
                password_hash((string) $password->value, PASSWORD_DEFAULT)
            );
        }

        return true;
    }

    /**
     * A hash of a random value, computed once per process with the same
     * algorithm and cost as setPassword(): never stored, never matched.
     */
    private static function decoyHash(): string
    {
        return self::$decoyHash ??= password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
    }

    public function hasPassword(): bool
    {
        return !is_null($this->passwordHash->value);
    }

    /**
     * @throws InvalidValueException when the password is longer than what the
     *         hash reads: bcrypt ignores every byte past the 72nd.
     */
    public function setPassword(Password $password): void
    {
        if ($password->value !== null && strlen($password->value) > Password::HASHED_BYTES) {
            throw new InvalidValueException(
                'Le mot de passe est trop long : 72 caractères au maximum (un caractère accentué en compte deux).'
            );
        }

        $this->passwordHash = new PasswordHash(
            $password->value ?
                password_hash($password->value, PASSWORD_DEFAULT)
                : null
        );
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }

    public function createWorkspace(
        Name $name,
        WorkspaceKind $kind = WorkspaceKind::SHARED,
    ): WorkspaceEntity {
        if (
            $this->workspaceCap->value > 0
            && $this->ownedWorkspaces->count() >= $this->workspaceCap->value
        ) {
            throw new OwnedWorkspaceCapException();
        }

        $workspace = new WorkspaceEntity($this, $name, $kind);
        $this->ownedWorkspaces->add($workspace);

        // Switch to the new workspace
        $this->currentWorkspace = $workspace;

        return $workspace;
    }

    /**
     * @return Traversable<WorkspaceEntity>
     * @throws Exception
     */
    public function getWorkspaces(): Traversable
    {
        foreach ($this->memberships as $membership) {
            if ($membership->isActive()) {
                yield $membership->getWorkspace();
            }
        }
    }

    /** @internal Set by the membership itself. */
    public function addMembership(WorkspaceMembershipEntity $membership): void
    {
        $this->memberships->add($membership);
    }

    /**
     * @return Traversable<WorkspaceEntity>
     * @throws Exception
     */
    public function getOwnedWorkspaces(): Traversable
    {
        return $this->ownedWorkspaces->getIterator();
    }

    public function hasWorkspace(WorkspaceEntity|Id $workspace): bool
    {
        $workspaceId = $workspace instanceof WorkspaceEntity
            ? $workspace->getId()
            : $workspace;

        /** @var WorkspaceEntity */
        foreach ($this->getWorkspaces() as $memberWorkspace) {
            if ($memberWorkspace->getId()->equals($workspaceId)) {
                return true;
            }
        }

        /** @var WorkspaceEntity */
        foreach ($this->ownedWorkspaces as $ownedWorkspace) {
            if ($ownedWorkspace->getId()->equals($workspaceId)) {
                return true;
            }
        }

        return false;
    }

    #[ORM\PostLoad]
    public function postLoad(): void
    {
        // A refresh re-hydrates the mapped array; the derived object must not
        // survive it.
        $this->preferencesCache = null;

        if (
            $this->accountOrigin === AccountOrigin::LOCAL
            && $this->ownedWorkspaces->count() == 0
        ) {
            $this->createDefaultWorkspace();
        }

        if (!$this->currentWorkspace) {
            $workspace = $this->ownedWorkspaces->first();
            $this->currentWorkspace = $workspace instanceof WorkspaceEntity
                ? $workspace
                : null;
        }
    }

    private function createDefaultWorkspace(): void
    {
        $this->createWorkspace(new Name('Personal'), WorkspaceKind::PERSONAL);
    }

    public function getCurrentWorkspace(): ?WorkspaceEntity
    {
        return $this->currentWorkspace;
    }

    public function setCurrentWorkspace(WorkspaceEntity $workspace): void
    {
        $this->currentWorkspace = $workspace;
    }

    public function getWorkspaceById(Id $id): WorkspaceEntity
    {
        /** @var WorkspaceEntity */
        foreach ($this->getWorkspaces() as $workspace) {
            if ($workspace->getId()->equals($id)) {
                return $workspace;
            }
        }

        /** @var WorkspaceEntity */
        foreach ($this->ownedWorkspaces as $workspace) {
            if ($workspace->getId()->equals($id)) {
                return $workspace;
            }
        }

        throw new WorkspaceNotFoundException($id);
    }
}
