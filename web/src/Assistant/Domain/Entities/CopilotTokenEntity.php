<?php

declare(strict_types=1);

namespace Assistant\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 16, PR 16.2: Hashed Bearer token (`dbx_cop_...`) strictly scoped to a single
 * `(user, workspace)` pair for the Chrome/Edge Copilot browser extension.
 * Only accepted on `/api/copilot/ext/*` endpoints; never persisted in plaintext.
 */
#[ORM\Entity]
#[ORM\Table(name: 'copilot_token')]
#[ORM\Index(name: 'idx_copilot_token_workspace', columns: ['workspace_id'])]
#[ORM\Index(name: 'idx_copilot_token_user', columns: ['user_id', 'workspace_id'])]
#[ORM\UniqueConstraint(name: 'uniq_copilot_token_hash', columns: ['token_hash'])]
class CopilotTokenEntity implements WorkspaceScoped
{
    public const LABEL_MAX = 120;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(type: Types::STRING, length: self::LABEL_MAX)]
    private string $label;

    #[ORM\Column(name: 'token_hash', type: Types::STRING, length: 64, unique: true)]
    private string $tokenHash;

    #[ORM\Column(name: 'token_prefix', type: Types::STRING, length: 20)]
    private string $tokenPrefix;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'last_used_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $lastUsedAt = null;

    #[ORM\Column(name: 'revoked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $revokedAt = null;

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $label,
        string $tokenHash,
        string $tokenPrefix,
    ) {
        $clean = trim($label);
        if ($clean === '' || mb_strlen($clean) > self::LABEL_MAX) {
            throw new InvalidArgumentException('Le libellé de la clé Copilote est requis (120 caractères max).');
        }
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->user = $user;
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

    public function getUser(): UserEntity
    {
        return $this->user;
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

    public function isActive(): bool
    {
        return $this->revokedAt === null;
    }

    public function markUsed(): void
    {
        $this->lastUsedAt = new DateTimeImmutable();
    }

    public function revoke(): void
    {
        if ($this->revokedAt === null) {
            $this->revokedAt = new DateTimeImmutable();
        }
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => (string) $this->id->getValue(),
            'label' => $this->label,
            'token_prefix' => $this->tokenPrefix,
            'user_id' => (string) $this->user->getId()->getValue(),
            'user_name' => trim($this->user->getFirstName()->value . ' ' . $this->user->getLastName()->value),
            'active' => $this->isActive(),
            'created_at' => $this->createdAt->getTimestamp(),
            'last_used_at' => $this->lastUsedAt?->getTimestamp(),
            'revoked_at' => $this->revokedAt?->getTimestamp(),
        ];
    }
}
