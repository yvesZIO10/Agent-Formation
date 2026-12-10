<?php

declare(strict_types=1);

namespace Workspace\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;

/**
 * Lot 14, PR 14.3: Hashed SCIM 2.0 bearer token scoped strictly to one workspace (Enterprise tier).
 * Raw secret is never persisted — only its SHA-256 hash (`token_hash`) and a short display prefix.
 */
#[ORM\Entity]
#[ORM\Table(name: 'scim_token')]
#[ORM\Index(name: 'IDX_SCIM_TOKEN_WS', columns: ['workspace_id', 'revoked_at'])]
#[ORM\Index(name: 'FK_SCIM_TOKEN_USER', columns: ['created_by_id'])]
#[ORM\UniqueConstraint(name: 'UNIQ_SCIM_TOKEN_HASH', columns: ['token_hash'])]
class ScimTokenEntity implements WorkspaceScoped
{
    public const LABEL_MAX = 120;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\Column(type: Types::STRING, length: self::LABEL_MAX)]
    private string $label;

    #[ORM\Column(name: 'token_hash', type: Types::STRING, length: 64, unique: true, options: ['fixed' => true])]
    private string $tokenHash;

    #[ORM\Column(name: 'token_prefix', type: Types::STRING, length: 20)]
    private string $tokenPrefix;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'created_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $createdBy;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'last_used_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $lastUsedAt = null;

    #[ORM\Column(name: 'revoked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $revokedAt = null;

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $createdBy,
        string $label,
        string $tokenHash,
        string $tokenPrefix,
    ) {
        $clean = trim($label);
        if ($clean === '' || mb_strlen($clean) > self::LABEL_MAX) {
            throw new InvalidArgumentException('Le libellé du jeton SCIM est requis (120 caractères max).');
        }
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->createdBy = $createdBy;
        $this->label = $clean;
        $this->tokenHash = $tokenHash;
        $this->tokenPrefix = mb_substr($tokenPrefix, 0, 20);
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

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function getTokenPrefix(): string
    {
        return $this->tokenPrefix;
    }

    public function getCreatedBy(): ?UserEntity
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getLastUsedAt(): ?DateTimeInterface
    {
        return $this->lastUsedAt;
    }

    public function getRevokedAt(): ?DateTimeInterface
    {
        return $this->revokedAt;
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function touchLastUsed(): void
    {
        $this->lastUsedAt = new DateTimeImmutable();
    }

    public function revoke(): void
    {
        if ($this->revokedAt === null) {
            $this->revokedAt = new DateTimeImmutable();
        }
    }
}
