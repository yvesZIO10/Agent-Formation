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
 * Lot 17, PR 17.1: Learner attempt for an AI Oral Roleplay scenario (`roleplay_attempt`).
 * Stores duration, timestamped transcript, deterministic rubric evaluation (PR 17.3),
 * and optional trainer manual review. Strictly workspace-scoped.
 */
#[ORM\Entity]
#[ORM\Table(name: 'roleplay_attempt')]
#[ORM\Index(name: 'idx_roleplay_attempt_workspace', columns: ['workspace_id'])]
#[ORM\Index(name: 'idx_roleplay_attempt_scenario_user', columns: ['scenario_id', 'user_id'])]
#[ORM\Index(name: 'fk_roleplay_attempt_user', columns: ['user_id'])]
#[ORM\Index(name: 'fk_roleplay_attempt_reviewer', columns: ['reviewer_id'])]
class RoleplayAttemptEntity implements WorkspaceScoped
{
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_EVALUATED = 'evaluated';
    public const STATUS_REVIEWED = 'reviewed';
    public const STATUS_CANCELLED = 'cancelled';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: RoleplayScenarioEntity::class)]
    #[ORM\JoinColumn(name: 'scenario_id', nullable: false, onDelete: 'CASCADE')]
    private RoleplayScenarioEntity $scenario;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(type: Types::STRING, length: 24, options: ['default' => 'in_progress'])]
    private string $status = self::STATUS_IN_PROGRESS;

    #[ORM\Column(name: 'duration_seconds', type: Types::INTEGER, options: ['default' => 0])]
    private int $durationSeconds = 0;

    #[ORM\Column(name: 'score_percent', type: Types::SMALLINT, nullable: true)]
    private ?int $scorePercent = null;

    #[ORM\Column(type: Types::BOOLEAN, nullable: true)]
    private ?bool $passed = null;

    /** @var list<array<string,mixed>>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $transcript = null;

    /** @var array<string,mixed>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $evaluation = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'reviewer_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $reviewer = null;

    #[ORM\Column(name: 'reviewer_note', type: Types::TEXT, nullable: true, length: 65535)]
    private ?string $reviewerNote = null;

    #[ORM\Column(name: 'reviewed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $reviewedAt = null;

    #[ORM\Column(name: 'started_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $startedAt;

    #[ORM\Column(name: 'completed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $completedAt = null;

    public function __construct(RoleplayScenarioEntity $scenario, UserEntity $user)
    {
        $this->id = new Id();
        $this->workspace = $scenario->getWorkspace();
        $this->scenario = $scenario;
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

    public function getScenario(): RoleplayScenarioEntity
    {
        return $this->scenario;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getDurationSeconds(): int
    {
        return $this->durationSeconds;
    }

    public function getScorePercent(): ?int
    {
        return $this->scorePercent;
    }

    public function isPassed(): ?bool
    {
        return $this->passed;
    }

    /**
     * @return list<array<string,mixed>>|null
     */
    public function getTranscript(): ?array
    {
        return $this->transcript;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function getEvaluation(): ?array
    {
        return $this->evaluation;
    }

    public function getReviewer(): ?UserEntity
    {
        return $this->reviewer;
    }

    public function getReviewerNote(): ?string
    {
        return $this->reviewerNote;
    }

    public function getReviewedAt(): ?DateTimeInterface
    {
        return $this->reviewedAt;
    }

    public function getStartedAt(): DateTimeInterface
    {
        return $this->startedAt;
    }

    public function getCompletedAt(): ?DateTimeInterface
    {
        return $this->completedAt;
    }

    /**
     * @param list<array<string,mixed>> $transcript
     */
    public function complete(int $durationSeconds, array $transcript): void
    {
        $this->durationSeconds = max(0, $durationSeconds);
        $this->transcript = $transcript;
        $this->status = self::STATUS_COMPLETED;
        $this->completedAt = new DateTimeImmutable();
    }

    /**
     * @param list<array<string,mixed>> $transcript
     */
    public function cancel(int $durationSeconds = 0, array $transcript = []): void
    {
        $this->durationSeconds = max(0, $durationSeconds);
        if ($transcript !== []) {
            $this->transcript = $transcript;
        }
        $this->status = self::STATUS_CANCELLED;
        $this->completedAt = new DateTimeImmutable();
    }

    /**
     * @param array<string,mixed> $evaluation
     */
    public function recordEvaluation(int $scorePercent, bool $passed, array $evaluation): void
    {
        $this->scorePercent = max(0, min(100, $scorePercent));
        $this->passed = $passed;
        $this->evaluation = $evaluation;
        $this->status = self::STATUS_EVALUATED;
    }

    public function review(UserEntity $reviewer, int $scorePercent, bool $passed, ?string $note): void
    {
        $this->reviewer = $reviewer;
        $this->scorePercent = max(0, min(100, $scorePercent));
        $this->passed = $passed;
        $this->reviewerNote = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 4000) : null;
        $this->reviewedAt = new DateTimeImmutable();
        $this->status = self::STATUS_REVIEWED;
    }
}
