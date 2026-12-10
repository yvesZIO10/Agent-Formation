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
 * Lot 15, PR 15.1: Hashed Bearer token for the external DemoBox MCP Server (`/mcp`).
 * Raw secret (`dbx_mcp_...`) is never persisted — only its SHA-256 hash (`token_hash`)
 * and a short display prefix. Scopes are strictly bounded to `read` and `draft` (Criteria 14).
 */
#[ORM\Entity]
#[ORM\Table(name: 'mcp_token')]
#[ORM\Index(name: 'idx_mcp_token_workspace', columns: ['workspace_id'])]
#[ORM\Index(name: 'fk_mcp_token_created_by', columns: ['created_by_id'])]
#[ORM\UniqueConstraint(name: 'uniq_mcp_token_hash', columns: ['token_hash'])]
class McpTokenEntity implements WorkspaceScoped
{
    public const LABEL_MAX = 120;
    public const SCOPE_READ = 'read';
    public const SCOPE_DRAFT = 'draft';
    public const ALLOWED_SCOPES = [self::SCOPE_READ, self::SCOPE_DRAFT];
    public const GRANT_PAT = 'pat';
    public const GRANT_OAUTH = 'oauth';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\Column(type: Types::STRING, length: self::LABEL_MAX)]
    private string $label;

    #[ORM\Column(name: 'token_hash', type: Types::STRING, length: 64, unique: true)]
    private string $tokenHash;

    #[ORM\Column(name: 'token_prefix', type: Types::STRING, length: 20)]
    private string $tokenPrefix;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $scopes;

    #[ORM\Column(name: 'grant_type', type: Types::STRING, length: 16, options: ['default' => 'pat'])]
    private string $grantType = self::GRANT_PAT;

    #[ORM\Column(name: 'client_name', type: Types::STRING, length: 120, nullable: true)]
    private ?string $clientName = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'created_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $createdBy;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'last_used_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $lastUsedAt = null;

    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $expiresAt = null;

    #[ORM\Column(name: 'revoked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $revokedAt = null;

    /**
     * @param list<string> $scopes
     */
    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $createdBy,
        string $label,
        string $tokenHash,
        string $tokenPrefix,
        array $scopes = [self::SCOPE_READ],
        string $grantType = self::GRANT_PAT,
        ?string $clientName = null,
        ?DateTimeInterface $expiresAt = null,
    ) {
        $clean = trim($label);
        if ($clean === '' || mb_strlen($clean) > self::LABEL_MAX) {
            throw new InvalidArgumentException('Le libellé du jeton MCP est requis (120 caractères max).');
        }
        $normalized = self::normalizeScopes($scopes);
        if ($normalized === []) {
            throw new InvalidArgumentException('Au moins une portée MCP valide est requise.');
        }

        $this->id = new Id();
        $this->workspace = $workspace;
        $this->createdBy = $createdBy;
        $this->label = $clean;
        $this->tokenHash = $tokenHash;
        $this->tokenPrefix = mb_substr($tokenPrefix, 0, 20);
        $this->scopes = $normalized;
        $this->grantType = $grantType === self::GRANT_OAUTH ? self::GRANT_OAUTH : self::GRANT_PAT;
        $this->clientName = $clientName !== null && trim($clientName) !== '' ? mb_substr(trim($clientName), 0, 120) : null;
        $this->expiresAt = $expiresAt;
        $this->createdAt = new DateTimeImmutable();
    }

    /**
     * @param array<mixed> $scopes
     * @return list<string>
     */
    public static function normalizeScopes(array $scopes): array
    {
        $valid = [];
        foreach ($scopes as $scope) {
            if (is_string($scope) && in_array($scope, self::ALLOWED_SCOPES, true) && !in_array($scope, $valid, true)) {
                $valid[] = $scope;
            }
        }
        if ($valid === []) {
            return [self::SCOPE_READ];
        }
        if (!in_array(self::SCOPE_READ, $valid, true)) {
            array_unshift($valid, self::SCOPE_READ);
        }

        return $valid;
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

    /** @return list<string> */
    public function getScopes(): array
    {
        return $this->scopes;
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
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

    public function getGrantType(): string
    {
        return $this->grantType;
    }

    public function getClientName(): ?string
    {
        return $this->clientName;
    }

    public function getExpiresAt(): ?DateTimeInterface
    {
        return $this->expiresAt;
    }

    public function isExpired(): bool
    {
        return $this->expiresAt !== null && $this->expiresAt <= new DateTimeImmutable();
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
