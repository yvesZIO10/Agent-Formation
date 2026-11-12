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
 * A person who started a course (lot 6, palier 2). Made by « Start », without
 * approval; it keeps an archived course open to whoever began it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'enrollment')]
#[ORM\UniqueConstraint(columns: ['course_id', 'user_id'])]
class EnrollmentEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: CourseEntity::class)]
    #[ORM\JoinColumn(name: 'course_id', nullable: false, onDelete: 'CASCADE')]
    private CourseEntity $course;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    /** The lesson opened last: where « Resume » leads. */
    #[ORM\ManyToOne(targetEntity: LessonEntity::class)]
    #[ORM\JoinColumn(name: 'last_lesson_id', nullable: true, onDelete: 'SET NULL')]
    private ?LessonEntity $lastLesson = null;

    #[ORM\Column(name: 'started_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $startedAt;

    #[ORM\Column(name: 'completed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $completedAt = null;

    public function __construct(CourseEntity $course, UserEntity $user)
    {
        $this->id = new Id();
        $this->workspace = $course->getWorkspace();
        $this->course = $course;
        $this->user = $user;
        $this->startedAt = new DateTimeImmutable();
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

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function getLastLesson(): ?LessonEntity
    {
        return $this->lastLesson;
    }

    public function open(LessonEntity $lesson): void
    {
        $this->lastLesson = $lesson;
    }

    public function getStartedAt(): DateTimeInterface
    {
        return $this->startedAt;
    }

    public function getCompletedAt(): ?DateTimeInterface
    {
        return $this->completedAt;
    }

    public function complete(?DateTimeInterface $at): void
    {
        $this->completedAt = $at;
    }
}
