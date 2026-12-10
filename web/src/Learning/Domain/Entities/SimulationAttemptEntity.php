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
 * Lot 13, PR 13.2: A learner's attempt on a DemoBox Mirror N1 `LessonEntity::SIMULATION`
 * (Guided practice or Evaluation certification mode).
 */
#[ORM\Entity]
#[ORM\Table(name: 'simulation_attempt')]
#[ORM\Index(name: 'IDX_SIM_ATTEMPT_WS_USER_LESSON', columns: ['workspace_id', 'user_id', 'lesson_id'])]
#[ORM\Index(name: 'IDX_SIM_ATTEMPT_LESSON_PASSED', columns: ['lesson_id', 'user_id', 'passed'])]
#[ORM\Index(name: 'FK_SIM_ATTEMPT_USER', columns: ['user_id'])]
class SimulationAttemptEntity implements WorkspaceScoped
{
    public const MODE_GUIDED = 'guided';
    public const MODE_EVALUATION = 'evaluation';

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

    #[ORM\Column(type: Types::STRING, length: 16, options: ['default' => 'evaluation'])]
    private string $mode;

    #[ORM\Column(name: 'steps_total', type: Types::INTEGER, options: ['default' => 0])]
    private int $stepsTotal;

    #[ORM\Column(name: 'steps_correct', type: Types::INTEGER, options: ['default' => 0])]
    private int $stepsCorrect;

    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    private int $mistakes;

    #[ORM\Column(name: 'hints_used', type: Types::INTEGER, options: ['default' => 0])]
    private int $hintsUsed;

    #[ORM\Column(name: 'score_percent', type: Types::SMALLINT, options: ['default' => 0])]
    private int $scorePercent;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $passed;

    #[ORM\Column(name: 'completed_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $completedAt;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    public function __construct(
        LessonEntity $lesson,
        UserEntity $user,
        string $mode,
        int $stepsTotal,
        int $stepsCorrect,
        int $mistakes,
        int $hintsUsed,
        int $scorePercent,
        bool $passed,
    ) {
        $this->id = new Id();
        $this->workspace = $lesson->getWorkspace();
        $this->lesson = $lesson;
        $this->user = $user;
        $this->mode = $mode === self::MODE_GUIDED ? self::MODE_GUIDED : self::MODE_EVALUATION;
        $this->stepsTotal = max(0, $stepsTotal);
        $this->stepsCorrect = max(0, min($this->stepsTotal, $stepsCorrect));
        $this->mistakes = max(0, $mistakes);
        $this->hintsUsed = max(0, $hintsUsed);
        $this->scorePercent = max(0, min(100, $scorePercent));
        $this->passed = $passed;
        $now = new DateTimeImmutable();
        $this->completedAt = $now;
        $this->createdAt = $now;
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

    public function getMode(): string
    {
        return $this->mode;
    }

    public function getStepsTotal(): int
    {
        return $this->stepsTotal;
    }

    public function getStepsCorrect(): int
    {
        return $this->stepsCorrect;
    }

    public function getMistakes(): int
    {
        return $this->mistakes;
    }

    public function getHintsUsed(): int
    {
        return $this->hintsUsed;
    }

    public function getScorePercent(): int
    {
        return $this->scorePercent;
    }

    public function isPassed(): bool
    {
        return $this->passed;
    }

    public function getCompletedAt(): DateTimeInterface
    {
        return $this->completedAt;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}
