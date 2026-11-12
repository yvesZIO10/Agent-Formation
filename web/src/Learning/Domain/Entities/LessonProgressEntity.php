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
 * Where a person is in a lesson (lot 6, palier 2): the second to resume at,
 * the furthest point reached, and when the lesson was finished.
 */
#[ORM\Entity]
#[ORM\Table(name: 'lesson_progress')]
#[ORM\UniqueConstraint(columns: ['lesson_id', 'user_id'])]
class LessonProgressEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: LessonEntity::class)]
    #[ORM\JoinColumn(name: 'lesson_id', nullable: false, onDelete: 'CASCADE')]
    private LessonEntity $lesson;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(name: 'position_ms', type: Types::INTEGER)]
    private int $positionMs = 0;

    #[ORM\Column(name: 'reached_ms', type: Types::INTEGER)]
    private int $reachedMs = 0;

    #[ORM\Column(name: 'completed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $completedAt = null;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    public function __construct(LessonEntity $lesson, UserEntity $user)
    {
        $this->id = new Id();
        $this->workspace = $lesson->getWorkspace();
        $this->lesson = $lesson;
        $this->user = $user;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function getLesson(): LessonEntity
    {
        return $this->lesson;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getPositionMs(): int
    {
        return $this->positionMs;
    }

    public function getReachedMs(): int
    {
        return $this->reachedMs;
    }

    public function getCompletedAt(): ?DateTimeInterface
    {
        return $this->completedAt;
    }

    /** Played to this point: the second to resume at, and the furthest point if beyond. */
    public function play(int $ms): void
    {
        $this->positionMs = max(0, $ms);
        $this->reachedMs = max($this->reachedMs, $this->positionMs);
        $this->updatedAt = new DateTimeImmutable();
    }

    /** Finished once: watching it again keeps the first date. */
    public function finish(): void
    {
        $this->completedAt ??= new DateTimeImmutable();
        $this->updatedAt = new DateTimeImmutable();
    }
}
