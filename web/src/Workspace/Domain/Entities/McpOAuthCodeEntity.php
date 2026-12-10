<?php

declare(strict_types=1);

namespace Workspace\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;

/**
 * Lot 15, PR 15.2: Single-use, short-TTL (5 minutes) OAuth 2.1 + PKCE (`S256`) authorization code
 * strictly scoped to one workspace and one consenting admin/owner user.
 */
#[ORM\Entity]
#[ORM\Table(name: 'mcp_oauth_code')]
#[ORM\Index(name: 'idx_mcp_oauth_code_workspace', columns: ['workspace_id'])]
#[ORM\Index(name: 'fk_mcp_oauth_code_user', columns: ['user_id'])]
#[ORM\UniqueConstraint(name: 'uniq_mcp_oauth_code_hash', columns: ['code_hash'])]
class McpOAuthCodeEntity implements WorkspaceScoped
{
    public const TTL_SECONDS = 300;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(name: 'client_id', type: Types::STRING, length: 64)]
    private string $clientId;

    #[ORM\Column(name: 'client_name', type: Types::STRING, length: 120)]
    private string $clientName;

    #[ORM\Column(name: 'code_hash', type: Types::STRING, length: 64, unique: true)]
    private string $codeHash;

    #[ORM\Column(name: 'redirect_uri', type: Types::STRING, length: 512)]
    private string $redirectUri;

    #[ORM\Column(name: 'code_challenge', type: Types::STRING, length: 128)]
    private string $codeChallenge;

    #[ORM\Column(name: 'code_challenge_method', type: Types::STRING, length: 10, options: ['default' => 'S256'])]
    private string $codeChallengeMethod = 'S256';

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $scopes;

    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $expiresAt;

    #[ORM\Column(name: 'used_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $usedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    /**
     * @param list<string> $scopes
     */
    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $clientId,
        string $clientName,
        string $codeHash,
        string $redirectUri,
        string $codeChallenge,
        array $scopes,
    ) {
        $now = new DateTimeImmutable();
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->user = $user;
        $this->clientId = $clientId;
        $this->clientName = mb_substr(trim($clientName), 0, 120);
        $this->codeHash = $codeHash;
        $this->redirectUri = $redirectUri;
        $this->codeChallenge = $codeChallenge;
        $this->codeChallengeMethod = 'S256';
        $this->scopes = McpTokenEntity::normalizeScopes($scopes);
        $this->createdAt = $now;
        $this->expiresAt = $now->modify('+' . self::TTL_SECONDS . ' seconds');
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

    public function getClientId(): string
    {
        return $this->clientId;
    }

    public function getClientName(): string
    {
        return $this->clientName;
    }

    public function getCodeHash(): string
    {
        return $this->codeHash;
    }

    public function getRedirectUri(): string
    {
        return $this->redirectUri;
    }

    public function getCodeChallenge(): string
    {
        return $this->codeChallenge;
    }

    public function getCodeChallengeMethod(): string
    {
        return $this->codeChallengeMethod;
    }

    /** @return list<string> */
    public function getScopes(): array
    {
        return $this->scopes;
    }

    public function getExpiresAt(): DateTimeInterface
    {
        return $this->expiresAt;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function isExpired(): bool
    {
        return $this->expiresAt <= new DateTimeImmutable();
    }

    public function isUsed(): bool
    {
        return $this->usedAt !== null;
    }

    public function markUsed(): void
    {
        if ($this->usedAt === null) {
            $this->usedAt = new DateTimeImmutable();
        }
    }
}
