<?php

declare(strict_types=1);

namespace Workspace\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\ValueObjects\Email;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Only the hash of the token is stored: the link exists in the email and
 * nowhere else. Accepting deletes the row, so a token works once.
 */
#[ORM\Entity]
#[ORM\Table(name: 'workspace_invitation')]
#[ORM\UniqueConstraint(columns: ['email', 'workspace_id'])]
#[ORM\HasLifecycleCallbacks]
class WorkspaceInvitationEntity implements WorkspaceScoped
{
    private const VALIDITY = '+7 days';

    /** A unique numeric identifier of the entity. */
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Embedded(class: Email::class, columnPrefix: false)]
    private Email $email;

    #[ORM\Column(type: Types::STRING, enumType: WorkspaceMembershipRole::class, length: 16)]
    private WorkspaceMembershipRole $role;

    #[ORM\Column(name: 'token_hash', type: Types::STRING, length: 64, unique: true)]
    private string $tokenHash;

    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $expiresAt;

    /** Creation date and time of the entity */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    /** The date and time when the entity was last modified. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class, inversedBy: 'invitations')]
    private WorkspaceEntity $workspace;

    /** The clear token, for the email of this request only. */
    private ?string $token = null;

    public function __construct(
        WorkspaceEntity $workspace,
        Email $email,
        WorkspaceMembershipRole $role = WorkspaceMembershipRole::LEARNER,
    ) {
        $this->id = new Id();
        $this->email = $email;
        $this->createdAt = new DateTimeImmutable();
        $this->workspace = $workspace;
        $this->renew($role);
    }

    /** A new link for this address: the previous one stops working. */
    public function renew(WorkspaceMembershipRole $role): void
    {
        $this->role = $role;
        $this->token = bin2hex(random_bytes(32));
        $this->tokenHash = self::hashToken($this->token);
        $this->expiresAt = new DateTimeImmutable(self::VALIDITY);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function getToken(): ?string
    {
        return $this->token;
    }

    public function isExpired(): bool
    {
        return $this->expiresAt <= new DateTimeImmutable();
    }

    public function getExpiresAt(): DateTimeInterface
    {
        return $this->expiresAt;
    }

    public function getRole(): WorkspaceMembershipRole
    {
        return $this->role;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getEmail(): Email
    {
        return $this->email;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    #[ORM\PreUpdate]
    public function setUpdatedAt(): void
    {
        $this->updatedAt = new DateTime();
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }
}
