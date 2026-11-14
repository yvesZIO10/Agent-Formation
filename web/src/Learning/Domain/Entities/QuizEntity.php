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
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The quiz of a quiz lesson (lot 6, palier 3): its rules. Its questions are
 * apart, in their order. Passed at 80 % by default, without a clock, and
 * tried as often as one likes, unless the creator says otherwise.
 */
#[ORM\Entity]
#[ORM\Table(name: 'quiz')]
class QuizEntity implements WorkspaceScoped
{
    public const PASS_DEFAULT = 80;
    public const LIMIT_MIN_S = 30;
    public const LIMIT_MAX_S = 4 * 3600;
    public const ATTEMPTS_MAX = 20;
    public const QUESTIONS_MAX = 50;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\OneToOne(targetEntity: LessonEntity::class)]
    #[ORM\JoinColumn(name: 'lesson_id', nullable: false, unique: true, onDelete: 'CASCADE')]
    private LessonEntity $lesson;

    /** The share of points to pass, in percent. */
    #[ORM\Column(name: 'pass_percent', type: Types::SMALLINT)]
    private int $passPercent = self::PASS_DEFAULT;

    /** The time to answer, in seconds; null: no clock. */
    #[ORM\Column(name: 'time_limit_s', type: Types::INTEGER, nullable: true)]
    private ?int $timeLimitS = null;

    /** How many tries a learner has; null: as many as they like. */
    #[ORM\Column(name: 'attempts_max', type: Types::SMALLINT, nullable: true)]
    private ?int $attemptsMax = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    public function __construct(LessonEntity $lesson)
    {
        if ($lesson->getType() !== LessonEntity::QUIZ) {
            throw new InvalidArgumentException('Only a quiz lesson has a quiz.');
        }
        $this->id = new Id();
        $this->workspace = $lesson->getWorkspace();
        $this->lesson = $lesson;
        $this->createdAt = $this->updatedAt = new DateTimeImmutable();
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

    public function getPassPercent(): int
    {
        return $this->passPercent;
    }

    public function getTimeLimitS(): ?int
    {
        return $this->timeLimitS;
    }

    public function getAttemptsMax(): ?int
    {
        return $this->attemptsMax;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function rule(int $passPercent, ?int $timeLimitS, ?int $attemptsMax): void
    {
        if ($passPercent < 1 || $passPercent > 100) {
            throw new InvalidArgumentException('The pass mark is from 1 to 100 %.');
        }
        if ($timeLimitS !== null && ($timeLimitS < self::LIMIT_MIN_S || $timeLimitS > self::LIMIT_MAX_S)) {
            throw new InvalidArgumentException('The clock gives from 30 seconds to 4 hours.');
        }
        if ($attemptsMax !== null && ($attemptsMax < 1 || $attemptsMax > self::ATTEMPTS_MAX)) {
            throw new InvalidArgumentException('A quiz is tried from 1 to ' . self::ATTEMPTS_MAX . ' times, or without limit.');
        }
        $this->passPercent = $passPercent;
        $this->timeLimitS = $timeLimitS;
        $this->attemptsMax = $attemptsMax;
        $this->updatedAt = new DateTimeImmutable();
    }
}
