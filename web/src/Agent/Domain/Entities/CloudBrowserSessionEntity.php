<?php

declare(strict_types=1);

namespace Agent\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Infrastructure\Security\WrappedDek;

/**
 * Lot 12, PR 12.1: Encrypted cloud browser session (`storageState` cookies/localStorage only,
 * zero passwords ever stored) bound to a workspace via WrappedDek envelope encryption,
 * with 30-day TTL and 1-click revocation.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cloud_browser_session')]
#[ORM\Index(name: 'IDX_CBS_WORKSPACE_STATUS', columns: ['workspace_id', 'status'])]
#[ORM\Index(name: 'IDX_CBS_WORKSPACE_DOMAIN', columns: ['workspace_id', 'domain'])]
#[ORM\Index(name: 'FK_CBS_USER', columns: ['created_by_id'])]
class CloudBrowserSessionEntity implements WorkspaceScoped
{
    public const STATUS_CONNECTING = 'connecting';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_NEEDS_REAUTH = 'needs_reauth';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_REVOKED = 'revoked';

    public const DEFAULT_TTL_DAYS = 30;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'created_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $createdBy;

    #[ORM\Column(name: 'domain', type: Types::STRING, length: 255)]
    private string $domain;

    #[ORM\Column(name: 'target_url', type: Types::STRING, length: 2048)]
    private string $targetUrl;

    #[ORM\Column(name: 'label', type: Types::STRING, length: 120, nullable: true)]
    private ?string $label;

    #[ORM\Column(name: 'status', type: Types::STRING, length: 24, options: ['default' => 'connecting'])]
    private string $status = self::STATUS_CONNECTING;

    #[ORM\Column(name: 'live_browser_session_id', type: Types::STRING, length: 64, nullable: true)]
    private ?string $liveBrowserSessionId = null;

    #[ORM\Column(name: 'live_stream_token', type: Types::STRING, length: 128, nullable: true)]
    private ?string $liveStreamToken = null;

    /** @var resource|string|null */
    #[ORM\Column(name: 'state_ciphertext', type: Types::BLOB, nullable: true)]
    private mixed $stateCiphertext = null;

    /** @var resource|string|null */
    #[ORM\Column(name: 'state_nonce', type: Types::BINARY, length: 32, nullable: true)]
    private mixed $stateNonce = null;

    /** @var resource|string|null */
    #[ORM\Column(name: 'wrapped_dek', type: Types::BINARY, length: 128, nullable: true)]
    private mixed $wrappedDek = null;

    /** @var resource|string|null */
    #[ORM\Column(name: 'wrapped_dek_nonce', type: Types::BINARY, length: 32, nullable: true)]
    private mixed $wrappedDekNonce = null;

    #[ORM\Column(name: 'kek_version', type: Types::INTEGER, nullable: true)]
    private ?int $kekVersion = null;

    #[ORM\Column(name: 'cookie_count', type: Types::INTEGER, options: ['default' => 0])]
    private int $cookieCount = 0;

    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $expiresAt = null;

    #[ORM\Column(name: 'last_used_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $lastUsedAt = null;

    #[ORM\Column(name: 'revoked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $revokedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    public function __construct(
        WorkspaceEntity $workspace,
        ?UserEntity $createdBy,
        string $domain,
        string $targetUrl,
        ?string $label = null,
    ) {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->createdBy = $createdBy;
        $this->domain = strtolower(trim($domain));
        $this->targetUrl = mb_substr(trim($targetUrl), 0, 2048);
        $this->label = $label !== null && trim($label) !== '' ? mb_substr(trim($label), 0, 120) : null;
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

    public function getCreatedBy(): ?UserEntity
    {
        return $this->createdBy;
    }

    public function getDomain(): string
    {
        return $this->domain;
    }

    public function getTargetUrl(): string
    {
        return $this->targetUrl;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function getStatus(): string
    {
        if (
            $this->status === self::STATUS_ACTIVE
            && $this->expiresAt !== null
            && $this->expiresAt <= new DateTimeImmutable()
        ) {
            return self::STATUS_EXPIRED;
        }

        return $this->status;
    }

    public function getLiveBrowserSessionId(): ?string
    {
        return $this->liveBrowserSessionId;
    }

    public function getLiveStreamToken(): ?string
    {
        return $this->liveStreamToken;
    }

    public function getCookieCount(): int
    {
        return $this->cookieCount;
    }

    public function getExpiresAt(): ?DateTimeInterface
    {
        return $this->expiresAt;
    }

    public function getLastUsedAt(): ?DateTimeInterface
    {
        return $this->lastUsedAt;
    }

    public function getRevokedAt(): ?DateTimeInterface
    {
        return $this->revokedAt;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function attachLiveSession(string $browserSessionId, string $streamToken): void
    {
        $this->liveBrowserSessionId = $browserSessionId;
        $this->liveStreamToken = $streamToken;
        $this->status = self::STATUS_CONNECTING;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function storeEncryptedState(
        string $ciphertext,
        string $nonce,
        WrappedDek $wrappedDek,
        int $cookieCount,
        int $ttlDays = self::DEFAULT_TTL_DAYS,
    ): void {
        $now = new DateTimeImmutable();
        $this->stateCiphertext = $ciphertext;
        $this->stateNonce = $nonce;
        $this->wrappedDek = $wrappedDek->ciphertext;
        $this->wrappedDekNonce = $wrappedDek->nonce;
        $this->kekVersion = $wrappedDek->version;
        $this->cookieCount = max(0, $cookieCount);
        $this->liveBrowserSessionId = null;
        $this->liveStreamToken = null;
        $this->status = self::STATUS_ACTIVE;
        $this->expiresAt = $now->modify("+{$ttlDays} days");
        $this->revokedAt = null;
        $this->updatedAt = $now;
    }

    public function markUsed(): void
    {
        $now = new DateTimeImmutable();
        $this->lastUsedAt = $now;
        $this->updatedAt = $now;
    }

    /** C18 trigger: session hit an authentication wall or expired during cloud capture. */
    public function markNeedsReauth(): void
    {
        $this->status = self::STATUS_NEEDS_REAUTH;
        $this->updatedAt = new DateTimeImmutable();
    }

    /** 1-click revocation: wipes all encrypted state & wrapped DEK material immediately. */
    public function revoke(): void
    {
        $now = new DateTimeImmutable();
        $this->status = self::STATUS_REVOKED;
        $this->liveBrowserSessionId = null;
        $this->liveStreamToken = null;
        $this->stateCiphertext = null;
        $this->stateNonce = null;
        $this->wrappedDek = null;
        $this->wrappedDekNonce = null;
        $this->kekVersion = null;
        $this->cookieCount = 0;
        $this->revokedAt = $now;
        $this->updatedAt = $now;
    }

    public function hasEncryptedState(): bool
    {
        return $this->stateCiphertext !== null
            && $this->stateNonce !== null
            && $this->wrappedDek !== null
            && $this->wrappedDekNonce !== null
            && $this->kekVersion !== null;
    }

    public function isUsable(): bool
    {
        return $this->getStatus() === self::STATUS_ACTIVE && $this->hasEncryptedState();
    }

    public function getStateCiphertextBytes(): ?string
    {
        return self::asBytes($this->stateCiphertext);
    }

    public function getStateNonceBytes(): ?string
    {
        return self::asBytes($this->stateNonce);
    }

    public function getWrappedDek(): ?WrappedDek
    {
        $ct = self::asBytes($this->wrappedDek);
        $nonce = self::asBytes($this->wrappedDekNonce);
        if ($ct === null || $nonce === null || $this->kekVersion === null) {
            return null;
        }

        return new WrappedDek($ct, $nonce, $this->kekVersion);
    }

    private static function asBytes(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_resource($value)) {
            rewind($value);
            $read = stream_get_contents($value);

            return is_string($read) ? $read : null;
        }

        return null;
    }
}
