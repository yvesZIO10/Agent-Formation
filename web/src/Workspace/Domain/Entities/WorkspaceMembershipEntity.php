<?php

declare(strict_types=1);

namespace Workspace\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipOrigin;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;
use Workspace\Domain\ValueObjects\WorkspaceMembershipStatus;

#[ORM\Entity]
#[ORM\Table(name: 'workspace_membership')]
#[ORM\UniqueConstraint(name: 'UNIQ_WORKSPACE_MEMBERSHIP_USER', columns: ['workspace_id', 'user_id'])]
final class WorkspaceMembershipEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(type: Types::STRING, enumType: WorkspaceMembershipRole::class, length: 16)]
    private WorkspaceMembershipRole $role;

    #[ORM\Column(type: Types::STRING, enumType: WorkspaceMembershipOrigin::class, length: 16)]
    private WorkspaceMembershipOrigin $origin;

    #[ORM\Column(type: Types::STRING, enumType: WorkspaceMembershipStatus::class, length: 16)]
    private WorkspaceMembershipStatus $status;

    #[ORM\ManyToOne(targetEntity: MicrosoftTenantConnectionEntity::class)]
    #[ORM\JoinColumn(name: 'tenant_connection_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?MicrosoftTenantConnectionEntity $tenantConnection;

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
        ?MicrosoftTenantConnectionEntity $tenantConnection = null,
    ) {
        if (($origin === WorkspaceMembershipOrigin::MICROSOFT) !== ($tenantConnection !== null)) {
            throw new InvalidArgumentException('Microsoft memberships require their tenant connection.');
        }
        if (
            $tenantConnection !== null
            && !$tenantConnection->getWorkspace()->getId()->equals($workspace->getId())
        ) {
            throw new InvalidArgumentException('Membership and tenant connection must share a workspace.');
        }

        $this->id = new Id();
        $this->workspace = $workspace;
        $this->user = $user;
        $this->role = $role;
        $this->origin = $origin;
        $this->status = WorkspaceMembershipStatus::ACTIVE;
        $this->tenantConnection = $tenantConnection;
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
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
    public function getTenantConnection(): ?MicrosoftTenantConnectionEntity
    {
        return $this->tenantConnection;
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

    /** The role now comes from Microsoft groups; the owner no longer sets it by hand (trou n°4). */
    public function followMicrosoft(MicrosoftTenantConnectionEntity $connection, WorkspaceMembershipRole $role): void
    {
        $this->origin = WorkspaceMembershipOrigin::MICROSOFT;
        $this->tenantConnection = $connection;
        $this->synchronizeRole($role);
        $this->bumpAuthorization();
    }

    /** Microsoft no longer sets this role (connection cut or unbound): the owner sets it again (27/10). */
    public function releaseFromMicrosoft(): void
    {
        if ($this->origin === WorkspaceMembershipOrigin::MICROSOFT) {
            $this->origin = WorkspaceMembershipOrigin::LOCAL;
            $this->tenantConnection = null;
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
        $this->authzVersion++;
        $this->user->revokeSessions();
        $this->updatedAt = new DateTimeImmutable();
    }
}
