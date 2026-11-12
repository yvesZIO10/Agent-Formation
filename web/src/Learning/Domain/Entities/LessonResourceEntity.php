<?php

declare(strict_types=1);

namespace Learning\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

/** A file joined to a lesson (lot 6): a resource to take away, whatever the kind of the lesson. */
#[ORM\Entity]
#[ORM\Table(name: 'lesson_resource')]
#[ORM\UniqueConstraint(columns: ['lesson_id', 'course_file_id'])]
class LessonResourceEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: LessonEntity::class)]
    #[ORM\JoinColumn(name: 'lesson_id', nullable: false, onDelete: 'CASCADE')]
    private LessonEntity $lesson;

    #[ORM\ManyToOne(targetEntity: CourseFileEntity::class)]
    #[ORM\JoinColumn(name: 'course_file_id', nullable: false, onDelete: 'CASCADE')]
    private CourseFileEntity $file;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    public function __construct(LessonEntity $lesson, CourseFileEntity $file)
    {
        $this->id = new Id();
        $this->workspace = $lesson->getWorkspace();
        $this->lesson = $lesson;
        $this->file = $file;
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

    public function getLesson(): LessonEntity
    {
        return $this->lesson;
    }

    public function getFile(): CourseFileEntity
    {
        return $this->file;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}
