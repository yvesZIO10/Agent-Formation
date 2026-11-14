<?php

declare(strict_types=1);

namespace Learning\Domain\Entities;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

/** A course in a path, at its place. A course deleted leaves the path. */
#[ORM\Entity]
#[ORM\Table(name: 'learning_path_item')]
#[ORM\UniqueConstraint(columns: ['path_id', 'course_id'])]
class LearningPathItemEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: LearningPathEntity::class)]
    #[ORM\JoinColumn(name: 'path_id', nullable: false, onDelete: 'CASCADE')]
    private LearningPathEntity $path;

    #[ORM\ManyToOne(targetEntity: CourseEntity::class)]
    #[ORM\JoinColumn(name: 'course_id', nullable: false, onDelete: 'CASCADE')]
    private CourseEntity $course;

    #[ORM\Column(type: Types::INTEGER)]
    private int $position;

    public function __construct(LearningPathEntity $path, CourseEntity $course, int $position)
    {
        $this->id = new Id();
        $this->workspace = $path->getWorkspace();
        $this->path = $path;
        $this->course = $course;
        $this->position = $position;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getPath(): LearningPathEntity
    {
        return $this->path;
    }

    public function getCourse(): CourseEntity
    {
        return $this->course;
    }

    public function getPosition(): int
    {
        return $this->position;
    }
}
