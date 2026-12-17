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

/**
 * Active local Chrome Agent bridge session bound strictly to one creator inside one workspace.
 * Tracks live presence (`last_seen_at`) and the creator's grouped "DemoBox" Chrome tabs.
 */
#[ORM\Entity]
#[ORM\Table(name: 'chrome_agent_session')]
#[ORM\UniqueConstraint(name: 'UNIQ_CAS_WORKSPACE_USER', columns: ['workspace_id', 'user_id'])]
#[ORM\Index(name: 'IDX_CAS_LAST_SEEN', columns: ['last_seen_at'])]
class ChromeAgentSessionEntity implements WorkspaceScoped
{
    public const STATUS_ONLINE = 'online';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_OFFLINE = 'offline';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(name: 'label', type: Types::STRING, length: 120, nullable: true)]
    private ?string $label = null;

    #[ORM\Column(name: 'status', type: Types::STRING, length: 24, options: ['default' => 'online'])]
    private string $status = self::STATUS_ONLINE;

    #[ORM\Column(name: 'tab_group_title', type: Types::STRING, length: 64, options: ['default' => 'DemoBox'])]
    private string $tabGroupTitle = 'DemoBox';

    /** @var list<array<string,mixed>>|null */
    #[ORM\Column(name: 'active_tabs_json', type: Types::JSON, nullable: true)]
    private ?array $activeTabs = null;

    #[ORM\Column(name: 'extension_version', type: Types::STRING, length: 32, nullable: true)]
    private ?string $extensionVersion = null;

    #[ORM\Column(name: 'last_seen_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $lastSeenAt;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    public function __construct(WorkspaceEntity $workspace, UserEntity $user, ?string $label = null)
    {
        $now = new DateTimeImmutable();
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->user = $user;
        $this->label = $label !== null && trim($label) !== '' ? mb_substr(trim($label), 0, 120) : null;
        $this->lastSeenAt = $now;
        $this->createdAt = $now;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getTabGroupTitle(): string
    {
        return $this->tabGroupTitle;
    }

    /** @return list<array<string,mixed>> */
    public function getActiveTabs(): array
    {
        return is_array($this->activeTabs) ? array_values($this->activeTabs) : [];
    }

    public function getExtensionVersion(): ?string
    {
        return $this->extensionVersion;
    }

    public function getLastSeenAt(): DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isOnline(int $ttlSeconds = 15, ?DateTimeImmutable $now = null): bool
    {
        if ($this->status !== self::STATUS_ONLINE) {
            return false;
        }
        $ref = $now ?? new DateTimeImmutable();

        return ($ref->getTimestamp() - $this->lastSeenAt->getTimestamp()) <= $ttlSeconds;
    }

    /**
     * @param list<array<string,mixed>> $tabs
     */
    public function touchHeartbeat(
        array $tabs,
        string $status = self::STATUS_ONLINE,
        ?string $label = null,
        ?string $tabGroupTitle = null,
        ?string $extensionVersion = null,
    ): void {
        $now = new DateTimeImmutable();
        $this->activeTabs = array_values($tabs);
        $this->status = in_array($status, [self::STATUS_ONLINE, self::STATUS_PAUSED, self::STATUS_OFFLINE], true)
            ? $status
            : self::STATUS_ONLINE;
        if ($label !== null && trim($label) !== '') {
            $this->label = mb_substr(trim($label), 0, 120);
        }
        if ($tabGroupTitle !== null && trim($tabGroupTitle) !== '') {
            $this->tabGroupTitle = mb_substr(trim($tabGroupTitle), 0, 64);
        }
        if ($extensionVersion !== null && trim($extensionVersion) !== '') {
            $this->extensionVersion = mb_substr(trim($extensionVersion), 0, 32);
        }
        $this->lastSeenAt = $now;
        $this->updatedAt = $now;
    }

    /**
     * @param list<array<string,mixed>> $tabs
     */
    public function updateActiveTabs(array $tabs): void
    {
        $now = new DateTimeImmutable();
        $this->activeTabs = array_values($tabs);
        $this->lastSeenAt = $now;
        $this->updatedAt = $now;
    }
}
