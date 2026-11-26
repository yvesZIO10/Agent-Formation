<?php

declare(strict_types=1);

namespace Agent\Domain\Entities;

use Agent\Domain\ValueObjects\WorkstationStatus;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/**
 * A paired machine. Only the SHA-256 of its token is stored: the token exists
 * on the machine and nowhere else. Revoked stations keep their history (C12).
 * It belongs to the person who paired it and takes only their requests
 * (décision du 10/11). Paired before that, it has nobody and takes nothing.
 */
#[ORM\Entity]
#[ORM\Table(name: 'workstation')]
class WorkstationEntity implements WorkspaceScoped
{
    /** Writing the last activity at most this often keeps polling read-only. */
    private const SEEN_PRECISION = '-1 minute';

    public const RUNTIME_IDLE = 'idle';
    public const RUNTIME_STATES = ['idle', 'exploring', 'rehearsing', 'recording', 'retouching', 'uploading', 'error'];
    public const BUSY_STATES = ['exploring', 'rehearsing', 'recording', 'retouching', 'uploading'];

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\Embedded(class: Name::class, columnPrefix: false)]
    private Name $name;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', onDelete: 'SET NULL')]
    private ?UserEntity $user;

    #[ORM\Column(type: Types::STRING, enumType: WorkstationStatus::class, length: 16)]
    private WorkstationStatus $status = WorkstationStatus::ACTIVE;

    #[ORM\Column(name: 'token_hash', type: Types::STRING, length: 64, unique: true)]
    private string $tokenHash;

    #[ORM\Column(name: 'last_seen_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $lastSeenAt = null;

    #[ORM\Column(name: 'agent_version', type: Types::STRING, length: 32, nullable: true)]
    private ?string $agentVersion = null;

    #[ORM\Column(name: 'os_version', type: Types::STRING, length: 120, nullable: true)]
    private ?string $osVersion = null;

    #[ORM\Column(name: 'runtime_state', type: Types::STRING, length: 24, options: ['default' => 'idle'])]
    private string $runtimeState = self::RUNTIME_IDLE;

    #[ORM\Column(name: 'disk_free_mb', type: Types::INTEGER, nullable: true)]
    private ?int $diskFreeMb = null;

    #[ORM\Column(name: 'last_error', type: Types::STRING, length: 500, nullable: true)]
    private ?string $lastError = null;

    /** @var array<string,mixed>|null */
    #[ORM\Column(name: 'telemetry_json', type: Types::JSON, nullable: true)]
    private ?array $telemetry = null;

    #[ORM\Column(name: 'last_heartbeat_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $lastHeartbeatAt = null;

    #[ORM\Column(name: 'revoked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $revokedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    /** The clear token, for the answer to the pairing only. */
    private ?string $token = null;

    public function __construct(WorkspaceEntity $workspace, Name $name, ?UserEntity $user = null)
    {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->name = $name;
        $this->user = $user;
        $this->token = bin2hex(random_bytes(32));
        $this->tokenHash = self::hashToken($this->token);
        $this->createdAt = new DateTimeImmutable();
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function getToken(): ?string
    {
        return $this->token;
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

    /** Who paired it: the only person whose requests it takes. */
    public function getUser(): ?UserEntity
    {
        return $this->user;
    }

    /** Active and heard from lately: the agent asks every few seconds. */
    public function isOnline(): bool
    {
        return $this->isActive() && $this->lastSeenAt !== null && $this->lastSeenAt > new DateTimeImmutable('-3 minutes');
    }

    public function getStatus(): WorkstationStatus
    {
        return $this->status;
    }

    public function isActive(): bool
    {
        return $this->status === WorkstationStatus::ACTIVE;
    }

    public function revoke(): void
    {
        $this->status = WorkstationStatus::REVOKED;
        $this->revokedAt = new DateTimeImmutable();
    }

    public function markSeen(): void
    {
        if ($this->lastSeenAt === null || $this->lastSeenAt < new DateTimeImmutable(self::SEEN_PRECISION)) {
            $this->lastSeenAt = new DateTimeImmutable();
        }
    }

    public function getLastSeenAt(): ?DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function getAgentVersion(): ?string
    {
        return $this->agentVersion;
    }

    public function getOsVersion(): ?string
    {
        return $this->osVersion;
    }

    public function getRuntimeState(): string
    {
        return $this->runtimeState;
    }

    public function getDiskFreeMb(): ?int
    {
        return $this->diskFreeMb;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    /** @return array<string,mixed>|null */
    public function getTelemetry(): ?array
    {
        return $this->telemetry;
    }

    public function getLastHeartbeatAt(): ?DateTimeImmutable
    {
        return $this->lastHeartbeatAt;
    }

    /**
     * Records a live telemetry heartbeat from the Windows workstation agent (Lot 9, PR 1).
     *
     * @param array<string,mixed>|null $metrics
     */
    public function recordHeartbeat(
        ?string $agentVersion = null,
        ?string $osVersion = null,
        ?string $runtimeState = null,
        ?int $diskFreeMb = null,
        ?string $lastError = null,
        ?array $metrics = null,
        bool $hasLastError = false,
    ): void {
        $now = new DateTimeImmutable();
        $this->lastSeenAt = $now;
        $this->lastHeartbeatAt = $now;
        if ($agentVersion !== null && trim($agentVersion) !== '') {
            $this->agentVersion = mb_substr(trim($agentVersion), 0, 32);
        }
        if ($osVersion !== null && trim($osVersion) !== '') {
            $this->osVersion = mb_substr(trim($osVersion), 0, 120);
        }
        if ($runtimeState !== null && in_array($runtimeState, self::RUNTIME_STATES, true)) {
            $this->runtimeState = $runtimeState;
        }
        if ($diskFreeMb !== null && $diskFreeMb >= 0) {
            $this->diskFreeMb = $diskFreeMb;
        }
        if ($hasLastError) {
            $clean = $lastError === null ? null : trim($lastError);
            $this->lastError = $clean === '' || $clean === null ? null : mb_substr($clean, 0, 500);
        }
        if ($metrics !== null) {
            $this->telemetry = $metrics;
        }
    }

    public function isOutdated(?string $targetVersion): bool
    {
        if ($targetVersion === null || trim($targetVersion) === '' || $this->agentVersion === null) {
            return false;
        }

        return version_compare(ltrim($this->agentVersion, 'vV'), ltrim(trim($targetVersion), 'vV'), '<');
    }

    public function liveStatus(?string $targetVersion = null): string
    {
        if (!$this->isActive()) {
            return 'revoked';
        }
        if (!$this->isOnline()) {
            return 'offline';
        }
        if ($this->runtimeState === 'error') {
            return 'error';
        }
        if (in_array($this->runtimeState, self::BUSY_STATES, true)) {
            return 'busy';
        }
        if ($this->isOutdated($targetVersion)) {
            return 'outdated';
        }

        return 'online';
    }

    public function getRevokedAt(): ?DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}
