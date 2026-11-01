<?php

declare(strict_types=1);

namespace Workspace\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipOrigin;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;
use Workspace\Domain\ValueObjects\WorkspaceMembershipStatus;

#[ORM\Entity]
#[ORM\Table(name: 'workspace_membership')]
#[ORM\UniqueConstraint(name: 'UNIQ_WORKSPACE_MEMBERSHIP_USER', columns: ['workspace_id', 'user_id'])]
final class WorkspaceMembershipEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class, inversedBy: 'memberships')]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class, inversedBy: 'memberships')]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(type: Types::STRING, enumType: WorkspaceMembershipRole::class, length: 16)]
    private WorkspaceMembershipRole $role;

    #[ORM\Column(type: Types::STRING, enumType: WorkspaceMembershipOrigin::class, length: 16)]
    private WorkspaceMembershipOrigin $origin;

    #[ORM\Column(type: Types::STRING, enumType: WorkspaceMembershipStatus::class, length: 16)]
    private WorkspaceMembershipStatus $status;

    #[ORM\Column(name: 'authz_version', type: Types::INTEGER, options: ['default' => 1])]
    private int $authzVersion = 1;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $updatedAt;

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $user,
        WorkspaceMembershipRole $role,
        WorkspaceMembershipOrigin $origin = WorkspaceMembershipOrigin::LOCAL,
    ) {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->user = $user;
        $this->role = $role;
        $this->origin = $origin;
        $this->status = WorkspaceMembershipStatus::ACTIVE;
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
        $user->addMembership($this);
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
    public function getRole(): WorkspaceMembershipRole
    {
        return $this->role;
    }
    public function getOrigin(): WorkspaceMembershipOrigin
    {
        return $this->origin;
    }
    public function getStatus(): WorkspaceMembershipStatus
    {
        return $this->status;
    }
    public function getAuthzVersion(): int
    {
        return $this->authzVersion;
    }
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function synchronizeRole(WorkspaceMembershipRole $role): void
    {
        if ($this->role !== $role || $this->status !== WorkspaceMembershipStatus::ACTIVE) {
            $this->role = $role;
            $this->status = WorkspaceMembershipStatus::ACTIVE;
            $this->bumpAuthorization();
        }
    }

    public function suspend(): void
    {
        if ($this->status === WorkspaceMembershipStatus::ACTIVE) {
            $this->status = WorkspaceMembershipStatus::SUSPENDED;
            $this->bumpAuthorization();
        }
    }

    public function revoke(): void
    {
        if ($this->status !== WorkspaceMembershipStatus::REVOKED) {
            $this->status = WorkspaceMembershipStatus::REVOKED;
            $this->bumpAuthorization();
        }
    }

    public function isActive(): bool
    {
        return $this->status === WorkspaceMembershipStatus::ACTIVE;
    }

    private function bumpAuthorization(): void
    {
        // The role is read on each request: nothing to revoke but this row.
        $this->authzVersion++;
        $this->updatedAt = new DateTimeImmutable();
    }
}
