<?php

declare(strict_types=1);

namespace Assistant\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 16, PR 16.1: Unanswered Copilot query captured when neither step signatures nor verified
 * workspace knowledge could help the learner — feeds creators with prioritized tutorial ideas.
 */
#[ORM\Entity]
#[ORM\Table(name: 'copilot_unanswered_gap')]
#[ORM\Index(name: 'idx_copilot_gap_ws_status', columns: ['workspace_id', 'status'])]
#[ORM\Index(name: 'fk_copilot_gap_user', columns: ['user_id'])]
class CopilotUnansweredGapEntity implements WorkspaceScoped
{
    public const STATUS_OPEN = 'open';
    public const STATUS_DISMISSED = 'dismissed';
    public const STATUS_CONVERTED = 'converted';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $user;

    #[ORM\Column(type: Types::STRING, length: 16, options: ['default' => 'web'])]
    private string $channel;

    #[ORM\Column(name: 'query_text', type: Types::STRING, length: 500)]
    private string $queryText;

    #[ORM\Column(name: 'url_host', type: Types::STRING, length: 191, nullable: true)]
    private ?string $urlHost = null;

    #[ORM\Column(name: 'url_path', type: Types::STRING, length: 255, nullable: true)]
    private ?string $urlPath = null;

    #[ORM\Column(name: 'process_name', type: Types::STRING, length: 120, nullable: true)]
    private ?string $processName = null;

    #[ORM\Column(name: 'window_title', type: Types::STRING, length: 255, nullable: true)]
    private ?string $windowTitle = null;

    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    private int $occurrences = 1;

    #[ORM\Column(type: Types::STRING, length: 16, options: ['default' => 'open'])]
    private string $status = self::STATUS_OPEN;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'last_seen_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $lastSeenAt;

    public function __construct(
        WorkspaceEntity $workspace,
        ?UserEntity $user,
        string $channel,
        string $queryText,
        ?string $urlHost = null,
        ?string $urlPath = null,
        ?string $processName = null,
        ?string $windowTitle = null,
    ) {
        $now = new DateTimeImmutable();
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->user = $user;
        $this->channel = $channel === CopilotStepSignatureEntity::CHANNEL_DESKTOP
            ? CopilotStepSignatureEntity::CHANNEL_DESKTOP
            : CopilotStepSignatureEntity::CHANNEL_WEB;
        $this->queryText = mb_substr(trim($queryText), 0, 500);
        $this->urlHost = $urlHost !== null && trim($urlHost) !== '' ? mb_substr(strtolower(trim($urlHost)), 0, 191) : null;
        $this->urlPath = $urlPath !== null && trim($urlPath) !== '' ? mb_substr(trim($urlPath), 0, 255) : null;
        $this->processName = $processName !== null && trim($processName) !== '' ? mb_substr(strtolower(trim($processName)), 0, 120) : null;
        $this->windowTitle = $windowTitle !== null && trim($windowTitle) !== '' ? mb_substr(trim($windowTitle), 0, 255) : null;
        $this->createdAt = $now;
        $this->lastSeenAt = $now;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getUser(): ?UserEntity
    {
        return $this->user;
    }

    public function getChannel(): string
    {
        return $this->channel;
    }

    public function getQueryText(): string
    {
        return $this->queryText;
    }

    public function getUrlHost(): ?string
    {
        return $this->urlHost;
    }

    public function getUrlPath(): ?string
    {
        return $this->urlPath;
    }

    public function getProcessName(): ?string
    {
        return $this->processName;
    }

    public function getWindowTitle(): ?string
    {
        return $this->windowTitle;
    }

    public function getOccurrences(): int
    {
        return $this->occurrences;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getLastSeenAt(): DateTimeInterface
    {
        return $this->lastSeenAt;
    }

    public function bump(): void
    {
        $this->occurrences++;
        $this->lastSeenAt = new DateTimeImmutable();
    }

    public function dismiss(): void
    {
        $this->status = self::STATUS_DISMISSED;
        $this->lastSeenAt = new DateTimeImmutable();
    }

    public function markConverted(): void
    {
        $this->status = self::STATUS_CONVERTED;
        $this->lastSeenAt = new DateTimeImmutable();
    }
}
