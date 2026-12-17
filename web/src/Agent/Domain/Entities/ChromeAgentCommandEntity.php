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
 * Single queued or completed command dispatched to a creator's local Chrome extension
 * inside the dedicated orange "DemoBox" tab group.
 */
#[ORM\Entity]
#[ORM\Table(name: 'chrome_agent_command')]
#[ORM\Index(name: 'IDX_CAC_SESSION_STATUS_CREATED', columns: ['session_id', 'status', 'created_at'])]
#[ORM\Index(name: 'IDX_CAC_WORKSPACE_USER_CREATED', columns: ['workspace_id', 'user_id', 'created_at'])]
class ChromeAgentCommandEntity implements WorkspaceScoped
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_TIMEOUT = 'timeout';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: ChromeAgentSessionEntity::class)]
    #[ORM\JoinColumn(name: 'session_id', nullable: false, onDelete: 'CASCADE')]
    private ChromeAgentSessionEntity $session;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(name: 'action', type: Types::STRING, length: 40)]
    private string $action;

    /** @var array<string,mixed>|null */
    #[ORM\Column(name: 'payload_json', type: Types::JSON, nullable: true)]
    private ?array $payload = null;

    #[ORM\Column(name: 'status', type: Types::STRING, length: 24, options: ['default' => 'pending'])]
    private string $status = self::STATUS_PENDING;

    /** @var array<string,mixed>|null */
    #[ORM\Column(name: 'result_json', type: Types::JSON, nullable: true)]
    private ?array $result = null;

    #[ORM\Column(name: 'error', type: Types::STRING, length: 512, nullable: true)]
    private ?string $error = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'started_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $startedAt = null;

    #[ORM\Column(name: 'completed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $completedAt = null;

    /**
     * @param array<string,mixed> $payload
     */
    public function __construct(
        ChromeAgentSessionEntity $session,
        string $action,
        array $payload = [],
    ) {
        $this->id = new Id();
        $this->session = $session;
        $this->workspace = $session->getWorkspace();
        $this->user = $session->getUser();
        $this->action = mb_substr(trim($action), 0, 40);
        $this->payload = $payload;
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

    public function getSession(): ChromeAgentSessionEntity
    {
        return $this->session;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    /** @return array<string,mixed> */
    public function getPayload(): array
    {
        return is_array($this->payload) ? $this->payload : [];
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    /** @return array<string,mixed>|null */
    public function getResult(): ?array
    {
        return $this->result;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getStartedAt(): ?DateTimeInterface
    {
        return $this->startedAt;
    }

    public function getCompletedAt(): ?DateTimeInterface
    {
        return $this->completedAt;
    }

    public function markRunning(): void
    {
        $this->status = self::STATUS_RUNNING;
        $this->startedAt = new DateTimeImmutable();
    }

    /**
     * @param array<string,mixed> $result
     */
    public function complete(bool $ok, array $result = [], ?string $error = null): void
    {
        $this->status = $ok ? self::STATUS_COMPLETED : self::STATUS_FAILED;
        $this->result = $result;
        $this->error = $error !== null && trim($error) !== '' ? mb_substr(trim($error), 0, 512) : null;
        $this->completedAt = new DateTimeImmutable();
    }

    public function markTimeout(string $reason): void
    {
        $this->status = self::STATUS_TIMEOUT;
        $this->error = mb_substr(trim($reason), 0, 512);
        $this->completedAt = new DateTimeImmutable();
    }
}
