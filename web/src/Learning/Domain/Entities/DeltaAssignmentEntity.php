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
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 14, PR 14.1: Automatic Delta Recertification assignment created idempotently
 * when a Major course version is published. Targets ONLY the changed lessons so
 * already-certified learners recertify quickly and earn an immutable v{N} certificate.
 */
#[ORM\Entity]
#[ORM\Table(name: 'delta_assignment')]
#[ORM\Index(name: 'IDX_DELTA_WS_USER_STATUS', columns: ['workspace_id', 'user_id', 'status'])]
#[ORM\Index(name: 'IDX_DELTA_COURSE_USER', columns: ['course_id', 'user_id', 'status'])]
#[ORM\Index(name: 'FK_DELTA_USER', columns: ['user_id'])]
#[ORM\UniqueConstraint(name: 'UNIQ_DELTA_IDEMPOTENT', columns: ['course_version_id', 'user_id'])]
class DeltaAssignmentEntity implements WorkspaceScoped
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_COMPLETED = 'completed';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: CourseEntity::class)]
    #[ORM\JoinColumn(name: 'course_id', nullable: false, onDelete: 'CASCADE')]
    private CourseEntity $course;

    #[ORM\ManyToOne(targetEntity: CourseVersionEntity::class)]
    #[ORM\JoinColumn(name: 'course_version_id', nullable: false, onDelete: 'CASCADE')]
    private CourseVersionEntity $courseVersion;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(name: 'from_version', type: Types::INTEGER, options: ['default' => 1])]
    private int $fromVersion;

    #[ORM\Column(name: 'to_version', type: Types::INTEGER, options: ['default' => 2])]
    private int $toVersion;

    /** @var list<string> */
    #[ORM\Column(name: 'lesson_ids', type: Types::JSON)]
    private array $lessonIds;

    #[ORM\Column(name: 'status', type: Types::STRING, length: 16, options: ['default' => 'pending'])]
    private string $status = self::STATUS_PENDING;

    #[ORM\Column(name: 'due_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $dueAt;

    #[ORM\Column(name: 'assigned_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $assignedAt;

    #[ORM\Column(name: 'completed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $completedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    /** @param list<string> $lessonIds */
    public function __construct(
        CourseVersionEntity $courseVersion,
        UserEntity $user,
        int $fromVersion,
        array $lessonIds,
        ?DateTimeImmutable $dueAt = null,
    ) {
        $now = new DateTimeImmutable();
        $this->id = new Id();
        $this->workspace = $courseVersion->getWorkspace();
        $this->course = $courseVersion->getCourse();
        $this->courseVersion = $courseVersion;
        $this->user = $user;
        $this->fromVersion = max(1, $fromVersion);
        $this->toVersion = $courseVersion->getVersionNumber();
        $this->lessonIds = array_values(array_unique($lessonIds));
        $this->dueAt = $dueAt;
        $this->assignedAt = $now;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getCourse(): CourseEntity
    {
        return $this->course;
    }

    public function getCourseVersion(): CourseVersionEntity
    {
        return $this->courseVersion;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function getFromVersion(): int
    {
        return $this->fromVersion;
    }

    public function getToVersion(): int
    {
        return $this->toVersion;
    }

    /** @return list<string> */
    public function getLessonIds(): array
    {
        return $this->lessonIds;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function getDueAt(): ?DateTimeInterface
    {
        return $this->dueAt;
    }

    public function getAssignedAt(): DateTimeInterface
    {
        return $this->assignedAt;
    }

    public function getCompletedAt(): ?DateTimeInterface
    {
        return $this->completedAt;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function markCompleted(): void
    {
        $now = new DateTimeImmutable();
        $this->status = self::STATUS_COMPLETED;
        $this->completedAt = $now;
        $this->updatedAt = $now;
    }
}
