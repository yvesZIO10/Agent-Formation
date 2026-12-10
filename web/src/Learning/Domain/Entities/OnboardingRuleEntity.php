<?php

declare(strict_types=1);

namespace Learning\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\TeamEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 14, PR 14.3 (Brief C3): Automatic onboarding rule mapping a workspace team / SCIM group
 * (or all new workspace members when `team === null`) to a published course or learning path.
 */
#[ORM\Entity]
#[ORM\Table(name: 'onboarding_rule')]
#[ORM\Index(name: 'IDX_ONBOARDING_RULE_WS', columns: ['workspace_id', 'team_id', 'active'])]
#[ORM\Index(name: 'FK_ONBOARDING_RULE_TEAM', columns: ['team_id'])]
#[ORM\Index(name: 'FK_ONBOARDING_RULE_USER', columns: ['created_by_id'])]
class OnboardingRuleEntity implements WorkspaceScoped
{
    public const KIND_COURSE = 'course';
    public const KIND_PATH = 'path';
    public const KINDS = [self::KIND_COURSE, self::KIND_PATH];

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: TeamEntity::class)]
    #[ORM\JoinColumn(name: 'team_id', nullable: true, onDelete: 'CASCADE')]
    private ?TeamEntity $team;

    #[ORM\Column(name: 'item_kind', type: Types::STRING, length: 16)]
    private string $itemKind;

    #[ORM\Column(name: 'item_id', type: 'uuid_binary')]
    private \Ramsey\Uuid\UuidInterface $itemId;

    #[ORM\Column(name: 'due_days', type: Types::INTEGER, nullable: true)]
    private ?int $dueDays;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
    private bool $active = true;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'created_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $createdBy;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    public function __construct(
        WorkspaceEntity $workspace,
        ?TeamEntity $team,
        string $itemKind,
        Id $itemId,
        ?int $dueDays,
        UserEntity $createdBy,
    ) {
        if (!in_array($itemKind, self::KINDS, true)) {
            throw new InvalidArgumentException('Type de contenu invalide (course ou path).');
        }
        if ($dueDays !== null && ($dueDays < 1 || $dueDays > 365)) {
            throw new InvalidArgumentException('L’échéance doit être comprise entre 1 et 365 jours.');
        }
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->team = $team;
        $this->itemKind = $itemKind;
        $this->itemId = $itemId->getValue();
        $this->dueDays = $dueDays;
        $this->createdBy = $createdBy;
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

    public function getTeam(): ?TeamEntity
    {
        return $this->team;
    }

    public function getItemKind(): string
    {
        return $this->itemKind;
    }

    public function getItemId(): Id
    {
        return new Id($this->itemId->toString());
    }

    public function getDueDays(): ?int
    {
        return $this->dueDays;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): void
    {
        $this->active = $active;
    }

    public function getCreatedBy(): ?UserEntity
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}
