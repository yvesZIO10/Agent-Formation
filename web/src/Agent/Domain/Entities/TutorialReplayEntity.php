<?php

declare(strict_types=1);

namespace Agent\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * One maintenance / update cycle of a filmed tutorial when its software evolves (Lot 8):
 * check which chapters changed, selectively re-record only those chapters, splice them into
 * the untouched chapters, and wait for creator validation before touching published courses.
 */
#[ORM\Entity]
#[ORM\Table(name: 'tutorial_replay')]
#[ORM\Index(name: 'idx_tutorial_replay_workspace_status', columns: ['workspace_id', 'status'])]
class TutorialReplayEntity implements WorkspaceScoped
{
    public const STATUS_CHECK_QUEUED = 'check_queued';
    public const STATUS_CHECKING = 'checking';
    public const STATUS_DIFF_READY = 'diff_ready';
    public const STATUS_UP_TO_DATE = 'up_to_date';
    public const STATUS_RECORDING_QUEUED = 'recording_queued';
    public const STATUS_RECORDING = 'recording';
    public const STATUS_SPLICING = 'splicing';
    public const STATUS_READY_FOR_VALIDATION = 'ready_for_validation';
    public const STATUS_VALIDATED = 'validated';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_FAILED = 'failed';

    public const ACTIVE_STATUSES = [
        self::STATUS_CHECK_QUEUED,
        self::STATUS_CHECKING,
        self::STATUS_DIFF_READY,
        self::STATUS_RECORDING_QUEUED,
        self::STATUS_RECORDING,
        self::STATUS_SPLICING,
        self::STATUS_READY_FOR_VALIDATION,
    ];

    public const DIFF_UNCHANGED = 'unchanged';
    public const DIFF_VISUAL_CHANGE = 'visual_change';
    public const DIFF_BROKEN = 'broken';
    public const DIFF_MANUAL = 'manual';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: TrainingRequestEntity::class)]
    #[ORM\JoinColumn(name: 'training_request_id', nullable: false, onDelete: 'CASCADE')]
    private TrainingRequestEntity $trainingRequest;

    #[ORM\ManyToOne(targetEntity: MediaAssetEntity::class)]
    #[ORM\JoinColumn(name: 'base_asset_id', nullable: false, onDelete: 'CASCADE')]
    private MediaAssetEntity $baseAsset;

    #[ORM\ManyToOne(targetEntity: MediaAssetEntity::class)]
    #[ORM\JoinColumn(name: 'candidate_asset_id', nullable: true, onDelete: 'SET NULL')]
    private ?MediaAssetEntity $candidateAsset = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'requested_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $requestedBy;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'validated_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $validatedBy = null;

    #[ORM\Column(name: 'target_version', type: Types::STRING, length: 64, nullable: true)]
    private ?string $targetVersion;

    #[ORM\Column(type: Types::STRING, length: 24)]
    private string $status;

    /** @var list<int> 1-based step numbers that must be re-recorded. */
    #[ORM\Column(name: 'changed_steps', type: Types::JSON)]
    private array $changedSteps = [];

    /** @var list<array<string,mixed>> Per-step comparison entries. */
    #[ORM\Column(name: 'step_diffs', type: Types::JSON)]
    private array $stepDiffs = [];

    #[ORM\Column(name: 'failure_reason', type: Types::STRING, length: 500, nullable: true)]
    private ?string $failureReason = null;

    #[ORM\Column(name: 'validated_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $validatedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    /**
     * @param list<int> $changedSteps
     * @param list<array<string,mixed>> $stepDiffs
     */
    public function __construct(
        TrainingRequestEntity $request,
        MediaAssetEntity $baseAsset,
        ?UserEntity $requestedBy,
        ?string $targetVersion = null,
        string $initialStatus = self::STATUS_CHECK_QUEUED,
        array $changedSteps = [],
        array $stepDiffs = [],
    ) {
        $this->id = new Id();
        $this->workspace = $request->getWorkspace();
        $this->trainingRequest = $request;
        $this->baseAsset = $baseAsset;
        $this->requestedBy = $requestedBy;
        $clean = $targetVersion === null ? null : trim($targetVersion);
        $this->targetVersion = $clean === '' || $clean === null ? null : mb_substr($clean, 0, 64);
        $this->status = $initialStatus;
        $this->changedSteps = $changedSteps;
        $this->stepDiffs = $stepDiffs;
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

    public function getTrainingRequest(): TrainingRequestEntity
    {
        return $this->trainingRequest;
    }

    public function getBaseAsset(): MediaAssetEntity
    {
        return $this->baseAsset;
    }

    public function getCandidateAsset(): ?MediaAssetEntity
    {
        return $this->candidateAsset;
    }

    public function getRequestedBy(): ?UserEntity
    {
        return $this->requestedBy;
    }

    public function getValidatedBy(): ?UserEntity
    {
        return $this->validatedBy;
    }

    public function getTargetVersion(): ?string
    {
        return $this->targetVersion;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    /** @return list<int> */
    public function getChangedSteps(): array
    {
        return array_values(array_map('intval', $this->changedSteps));
    }

    /** @return list<array<string,mixed>> */
    public function getStepDiffs(): array
    {
        return $this->stepDiffs;
    }

    public function getFailureReason(): ?string
    {
        return $this->failureReason;
    }

    public function getValidatedAt(): ?DateTimeInterface
    {
        return $this->validatedAt;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function markChecking(): void
    {
        $this->status = self::STATUS_CHECKING;
        $this->failureReason = null;
        $this->touch();
    }

    public function markCheckQueued(): void
    {
        $this->status = self::STATUS_CHECK_QUEUED;
        $this->touch();
    }

    /**
     * @param list<int> $changedSteps
     * @param list<array<string,mixed>> $stepDiffs
     */
    public function recordDiff(array $changedSteps, array $stepDiffs, ?string $detectedVersion = null): void
    {
        if ($detectedVersion !== null && trim($detectedVersion) !== '') {
            $this->targetVersion = mb_substr(trim($detectedVersion), 0, 64);
        }
        $this->changedSteps = $changedSteps;
        $this->stepDiffs = $stepDiffs;
        $this->failureReason = null;
        $this->status = $changedSteps === [] ? self::STATUS_UP_TO_DATE : self::STATUS_DIFF_READY;
        $this->touch();
    }

    /** @param list<int> $steps */
    public function queueRecording(array $steps): void
    {
        $this->changedSteps = $steps;
        $this->status = self::STATUS_RECORDING_QUEUED;
        $this->failureReason = null;
        $this->touch();
    }

    public function markRecording(): void
    {
        $this->status = self::STATUS_RECORDING;
        $this->failureReason = null;
        $this->touch();
    }

    public function markRecordingQueued(): void
    {
        $this->status = self::STATUS_RECORDING_QUEUED;
        $this->touch();
    }

    public function attachCandidate(MediaAssetEntity $candidate): void
    {
        $this->candidateAsset = $candidate;
        $this->status = self::STATUS_SPLICING;
        $this->failureReason = null;
        $this->touch();
    }

    public function markReadyForValidation(): void
    {
        $this->status = self::STATUS_READY_FOR_VALIDATION;
        $this->failureReason = null;
        $this->touch();
    }

    public function validate(UserEntity $validator): void
    {
        $this->status = self::STATUS_VALIDATED;
        $this->validatedBy = $validator;
        $this->validatedAt = new DateTimeImmutable();
        $this->failureReason = null;
        $this->touch();
    }

    public function reject(?UserEntity $actor = null): void
    {
        $this->status = self::STATUS_REJECTED;
        if ($actor !== null) {
            $this->validatedBy = $actor;
            $this->validatedAt = new DateTimeImmutable();
        }
        $this->touch();
    }

    public function fail(?string $reason): void
    {
        $this->status = self::STATUS_FAILED;
        $this->failureReason = $reason === null || trim($reason) === '' ? null : mb_substr(trim($reason), 0, 500);
        $this->touch();
    }

    private function touch(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }
}
