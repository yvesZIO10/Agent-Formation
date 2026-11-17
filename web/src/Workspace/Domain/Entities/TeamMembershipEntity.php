<?php

declare(strict_types=1);

namespace Workspace\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipOrigin;

/** The origin tells a manual addition from a directory synchronisation (C2). */
#[ORM\Entity]
#[ORM\Table(name: 'team_membership')]
#[ORM\UniqueConstraint(name: 'UNIQ_TEAM_MEMBERSHIP_USER', columns: ['team_id', 'user_id'])]
final class TeamMembershipEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: TeamEntity::class, inversedBy: 'memberships')]
    #[ORM\JoinColumn(name: 'team_id', nullable: false, onDelete: 'CASCADE')]
    private TeamEntity $team;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(type: Types::STRING, enumType: WorkspaceMembershipOrigin::class, length: 16)]
    private WorkspaceMembershipOrigin $origin;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    /** The lead of the team (lot 6, palier 7, PR 4): follows it and assigns to it, keeping their role. */
    #[ORM\Column(name: 'is_lead', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $lead = false;

    public function __construct(
        TeamEntity $team,
        WorkspaceEntity $workspace,
        UserEntity $user,
        WorkspaceMembershipOrigin $origin,
    ) {
        $this->id = new Id();
        $this->team = $team;
        $this->workspace = $workspace;
        $this->user = $user;
        $this->origin = $origin;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function isLead(): bool
    {
        return $this->lead;
    }

    public function lead(bool $lead): void
    {
        $this->lead = $lead;
    }
}
