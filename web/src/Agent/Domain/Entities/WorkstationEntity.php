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

    public function getRevokedAt(): ?DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}
