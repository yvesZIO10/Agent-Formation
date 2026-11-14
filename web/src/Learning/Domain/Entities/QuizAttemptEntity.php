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
 * One try of a quiz by one person (lot 6, palier 3). Open from its start to
 * its handing in; then it keeps its score, whether it passed, and the
 * correction as it was given: a quiz changed later changes neither.
 * What the follow-up of palier 4 reads.
 */
#[ORM\Entity]
#[ORM\Table(name: 'quiz_attempt')]
#[ORM\Index(columns: ['quiz_id', 'user_id'])]
class QuizAttemptEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: QuizEntity::class)]
    #[ORM\JoinColumn(name: 'quiz_id', nullable: false, onDelete: 'CASCADE')]
    private QuizEntity $quiz;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(name: 'started_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $startedAt;

    /** The end of the clock, when the quiz has one. */
    #[ORM\Column(name: 'deadline_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $deadlineAt;

    #[ORM\Column(name: 'submitted_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $submittedAt = null;

    /** @var array<string,mixed>|null What was answered, by question id. */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $answers = null;

    /** @var list<array<string,mixed>>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $correction = null;

    #[ORM\Column(name: 'score_percent', type: Types::SMALLINT, nullable: true)]
    private ?int $scorePercent = null;

    #[ORM\Column(type: Types::BOOLEAN, nullable: true)]
    private ?bool $passed = null;

    /** Handed in after the clock: answers not counted. */
    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $late = false;

    public function __construct(QuizEntity $quiz, UserEntity $user)
    {
        $this->id = new Id();
        $this->workspace = $quiz->getWorkspace();
        $this->quiz = $quiz;
        $this->user = $user;
        $this->startedAt = new DateTimeImmutable();
        $limit = $quiz->getTimeLimitS();
        $this->deadlineAt = $limit === null ? null : $this->startedAt->modify("+$limit seconds");
    }

    /**
     * @param array<string,mixed> $answers
     * @param list<array<string,mixed>> $correction
     */
    public function handIn(array $answers, array $correction, int $scorePercent, bool $passed, bool $late): void
    {
        $this->answers = $answers;
        $this->correction = $correction;
        $this->scorePercent = $scorePercent;
        $this->passed = $passed;
        $this->late = $late;
        $this->submittedAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getQuiz(): QuizEntity
    {
        return $this->quiz;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function getStartedAt(): DateTimeInterface
    {
        return $this->startedAt;
    }

    public function getDeadlineAt(): ?DateTimeInterface
    {
        return $this->deadlineAt;
    }

    public function getSubmittedAt(): ?DateTimeInterface
    {
        return $this->submittedAt;
    }

    public function isOpen(): bool
    {
        return $this->submittedAt === null;
    }

    /** @return array<string,mixed>|null What was answered, by question id: the follow-up of palier 4 reads it. */
    public function getAnswers(): ?array
    {
        return $this->answers;
    }

    /** @return list<array<string,mixed>>|null */
    public function getCorrection(): ?array
    {
        return $this->correction;
    }

    public function getScorePercent(): ?int
    {
        return $this->scorePercent;
    }

    public function isPassed(): bool
    {
        return $this->passed === true;
    }

    public function isLate(): bool
    {
        return $this->late;
    }
}
