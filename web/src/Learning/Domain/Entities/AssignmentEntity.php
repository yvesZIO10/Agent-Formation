<?php

declare(strict_types=1);

namespace Learning\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\TeamEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A course or a path given to follow (lot 6, palier 4): to one person, to a
 * team, or to the whole company. Who has it is read at the time asked, so a
 * team's assignment follows its members. Mandatory: a due date, reminders,
 * and « late » once passed; advised: in « To do », nothing more.
 */
#[ORM\Entity]
#[ORM\Table(name: 'assignment')]
#[ORM\Index(columns: ['workspace_id', 'created_at'])]
class AssignmentEntity implements WorkspaceScoped
{
    public const PERSON = 'user';
    public const TEAM = 'team';
    public const COMPANY = 'company';
    public const TARGETS = [self::PERSON, self::TEAM, self::COMPANY];

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: CourseEntity::class)]
    #[ORM\JoinColumn(name: 'course_id', nullable: true, onDelete: 'CASCADE')]
    private ?CourseEntity $course;

    #[ORM\ManyToOne(targetEntity: LearningPathEntity::class)]
    #[ORM\JoinColumn(name: 'path_id', nullable: true, onDelete: 'CASCADE')]
    private ?LearningPathEntity $path;

    #[ORM\Column(type: Types::STRING, length: 10)]
    private string $target;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: true, onDelete: 'CASCADE')]
    private ?UserEntity $user;

    #[ORM\ManyToOne(targetEntity: TeamEntity::class)]
    #[ORM\JoinColumn(name: 'team_id', nullable: true, onDelete: 'CASCADE')]
    private ?TeamEntity $team;

    /** The last day to finish it: the end of that day counts. */
    #[ORM\Column(name: 'due_on', type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $dueOn;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $mandatory;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'assigned_by_id', onDelete: 'SET NULL')]
    private ?UserEntity $assignedBy;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $by,
        CourseEntity|LearningPathEntity $item,
        UserEntity|TeamEntity|null $to,
        ?DateTimeInterface $dueOn,
        bool $mandatory,
    ) {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->assignedBy = $by;
        $this->course = $item instanceof CourseEntity ? $item : null;
        $this->path = $item instanceof LearningPathEntity ? $item : null;
        $this->user = $to instanceof UserEntity ? $to : null;
        $this->team = $to instanceof TeamEntity ? $to : null;
        $this->target = match (true) {
            $to instanceof UserEntity => self::PERSON,
            $to instanceof TeamEntity => self::TEAM,
            default => self::COMPANY,
        };
        $this->dueOn = $dueOn;
        $this->mandatory = $mandatory;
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

    public function getItem(): CourseEntity|LearningPathEntity
    {
        return $this->course ?? $this->path ?? throw new \LogicException('An assignment holds a course or a path.');
    }

    public function getTarget(): string
    {
        return $this->target;
    }

    public function getUser(): ?UserEntity
    {
        return $this->user;
    }

    public function getTeam(): ?TeamEntity
    {
        return $this->team;
    }

    public function getDueOn(): ?DateTimeInterface
    {
        return $this->dueOn;
    }

    public function isMandatory(): bool
    {
        return $this->mandatory;
    }

    public function getAssignedBy(): ?UserEntity
    {
        return $this->assignedBy;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function plan(?DateTimeInterface $dueOn, bool $mandatory): void
    {
        $this->dueOn = $dueOn;
        $this->mandatory = $mandatory;
    }
}
