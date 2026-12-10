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
 * Lot 13, PR 13.3: Ephemeral DemoBox Mirror Niveau 2 streamed sandbox session on `demo-browser`.
 * Strictly isolated by `workspace_id` AND `user_id`, with a hard 10-minute (600 s) ceiling
 * enforced both in PHP and inside `demo-browser`, and metered via `browser:mirror_n2:minute`.
 */
#[ORM\Entity]
#[ORM\Table(name: 'mirror_sandbox_session')]
#[ORM\Index(name: 'IDX_MIRROR_N2_WS_USER', columns: ['workspace_id', 'user_id', 'status'])]
#[ORM\Index(name: 'IDX_MIRROR_N2_LESSON_USER', columns: ['lesson_id', 'user_id'])]
#[ORM\Index(name: 'FK_MIRROR_N2_USER', columns: ['user_id'])]
class MirrorSandboxSessionEntity implements WorkspaceScoped
{
    public const MAX_DURATION_SECONDS = 600;
    public const MAX_BILLABLE_MINUTES = 10;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_CLOSED = 'closed';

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

    #[ORM\Column(name: 'browser_session_id', type: Types::STRING, length: 64)]
    private string $browserSessionId;

    #[ORM\Column(name: 'stream_token', type: Types::STRING, length: 128)]
    private string $streamToken;

    #[ORM\Column(name: 'target_url', type: Types::STRING, length: 2000)]
    private string $targetUrl;

    #[ORM\Column(name: 'status', type: Types::STRING, length: 16, options: ['default' => 'active'])]
    private string $status = self::STATUS_ACTIVE;

    #[ORM\Column(name: 'current_step_index', type: Types::INTEGER, options: ['default' => 0])]
    private int $currentStepIndex = 0;

    #[ORM\Column(name: 'steps_verified', type: Types::INTEGER, options: ['default' => 0])]
    private int $stepsVerified = 0;

    #[ORM\Column(name: 'steps_total', type: Types::INTEGER, options: ['default' => 0])]
    private int $stepsTotal;

    #[ORM\Column(name: 'step_actions_count', type: Types::INTEGER, options: ['default' => 0])]
    private int $stepActionsCount = 0;

    #[ORM\Column(name: 'billed_minutes', type: Types::INTEGER, options: ['default' => 0])]
    private int $billedMinutes = 0;

    #[ORM\Column(name: 'started_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $startedAt;

    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $expiresAt;

    #[ORM\Column(name: 'closed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $closedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    public function __construct(
        LessonEntity $lesson,
        UserEntity $user,
        string $browserSessionId,
        string $streamToken,
        string $targetUrl,
        int $stepsTotal,
        int $maxDurationSeconds = self::MAX_DURATION_SECONDS,
    ) {
        $now = new DateTimeImmutable();
        $bounded = max(30, min(self::MAX_DURATION_SECONDS, $maxDurationSeconds));

        $this->id = new Id();
        $this->workspace = $lesson->getWorkspace();
        $this->lesson = $lesson;
        $this->user = $user;
        $this->browserSessionId = trim($browserSessionId);
        $this->streamToken = trim($streamToken);
        $this->targetUrl = mb_substr(trim($targetUrl), 0, 2000);
        $this->stepsTotal = max(0, $stepsTotal);
        $this->startedAt = $now;
        $this->expiresAt = $now->modify('+' . $bounded . ' seconds');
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

    public function getLesson(): LessonEntity
    {
        return $this->lesson;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function getBrowserSessionId(): string
    {
        return $this->browserSessionId;
    }

    public function getStreamToken(): string
    {
        return $this->streamToken;
    }

    public function getTargetUrl(): string
    {
        return $this->targetUrl;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isExpired(?DateTimeImmutable $now = null): bool
    {
        $ref = $now ?? new DateTimeImmutable();

        return $ref->getTimestamp() >= $this->expiresAt->getTimestamp();
    }

    public function remainingSeconds(?DateTimeImmutable $now = null): int
    {
        if (!$this->isActive()) {
            return 0;
        }
        $ref = $now ?? new DateTimeImmutable();

        return max(0, $this->expiresAt->getTimestamp() - $ref->getTimestamp());
    }

    /**
     * Elapsed billable minutes (rounded up, minimum 1 minute once started, capped at 10 minutes).
     */
    public function elapsedMinutesBillable(?DateTimeImmutable $now = null): int
    {
        $end = $this->closedAt ?? ($now ?? new DateTimeImmutable());
        $cappedEnd = min($end->getTimestamp(), $this->expiresAt->getTimestamp());
        $elapsedSeconds = max(1, $cappedEnd - $this->startedAt->getTimestamp());

        return max(1, min(self::MAX_BILLABLE_MINUTES, (int) ceil($elapsedSeconds / 60)));
    }

    public function getCurrentStepIndex(): int
    {
        return $this->currentStepIndex;
    }

    public function getStepsVerified(): int
    {
        return $this->stepsVerified;
    }

    public function getStepsTotal(): int
    {
        return $this->stepsTotal;
    }

    public function getStepActionsCount(): int
    {
        return $this->stepActionsCount;
    }

    public function recordStepAction(): void
    {
        $this->stepActionsCount++;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function getBilledMinutes(): int
    {
        return $this->billedMinutes;
    }

    public function getStartedAt(): DateTimeInterface
    {
        return $this->startedAt;
    }

    public function getExpiresAt(): DateTimeInterface
    {
        return $this->expiresAt;
    }

    public function getClosedAt(): ?DateTimeInterface
    {
        return $this->closedAt;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function advanceStep(): void
    {
        $this->stepsVerified++;
        $this->stepActionsCount = 0;
        if ($this->currentStepIndex + 1 < $this->stepsTotal) {
            $this->currentStepIndex++;
        }
        $this->updatedAt = new DateTimeImmutable();
    }

    public function recordBilledMinutes(int $totalBilled): void
    {
        $this->billedMinutes = max($this->billedMinutes, min(self::MAX_BILLABLE_MINUTES, $totalBilled));
        $this->updatedAt = new DateTimeImmutable();
    }

    public function markCompleted(): void
    {
        $now = new DateTimeImmutable();
        $this->status = self::STATUS_COMPLETED;
        $this->closedAt = $now;
        $this->updatedAt = $now;
    }

    public function markExpired(): void
    {
        $now = new DateTimeImmutable();
        $this->status = self::STATUS_EXPIRED;
        $this->closedAt = $now;
        $this->updatedAt = $now;
    }

    public function markClosed(): void
    {
        $now = new DateTimeImmutable();
        $this->status = self::STATUS_CLOSED;
        $this->closedAt = $now;
        $this->updatedAt = $now;
    }
}
