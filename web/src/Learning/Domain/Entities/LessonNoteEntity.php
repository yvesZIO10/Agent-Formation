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
 * A personal note on a lesson (lot 6, palier 2), seen by its author alone,
 * at a moment of the video when the lesson plays.
 */
#[ORM\Entity]
#[ORM\Table(name: 'lesson_note')]
#[ORM\Index(columns: ['user_id', 'lesson_id'])]
class LessonNoteEntity implements WorkspaceScoped
{
    public const BODY_MAX = 5000;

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

    #[ORM\Column(name: 'body', type: Types::TEXT)]
    private string $body;

    /** The moment of the video the note speaks of; null for a lesson that does not play. */
    #[ORM\Column(name: 'at_ms', type: Types::INTEGER, nullable: true)]
    private ?int $atMs;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    public function __construct(LessonEntity $lesson, UserEntity $user, string $body, ?int $atMs)
    {
        $this->id = new Id();
        $this->workspace = $lesson->getWorkspace();
        $this->lesson = $lesson;
        $this->user = $user;
        $this->body = $body;
        $this->atMs = $atMs === null ? null : max(0, $atMs);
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

    public function getLesson(): LessonEntity
    {
        return $this->lesson;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getAtMs(): ?int
    {
        return $this->atMs;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function rewrite(string $body): void
    {
        $this->body = $body;
        $this->updatedAt = new DateTimeImmutable();
    }
}
