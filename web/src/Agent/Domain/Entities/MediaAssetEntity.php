<?php

declare(strict_types=1);

namespace Agent\Domain\Entities;

use Agent\Domain\ValueObjects\TrainingSoftware;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The video of a recording: sent by the workstation in parts to the private
 * bucket, then made into encrypted HLS by the media worker. Its chapters are
 * the steps of the filmed version, timed by the agent on the exported video.
 */
#[ORM\Entity]
#[ORM\Table(name: 'media_asset')]
#[ORM\Index(columns: ['status', 'updated_at'])]
#[ORM\Index(name: 'ix_media_sha_workspace', columns: ['sha256', 'workspace_id'])]
class MediaAssetEntity implements WorkspaceScoped
{
    public const UPLOADING = 'uploading';
    public const PROCESSING = 'processing';
    public const READY = 'ready';
    public const FAILED = 'failed';
    /** The montage with the voice-over (lot 5): waited for, done, or given up (the video stays as filmed). */
    public const MONTAGE_PENDING = 'pending';
    public const MONTAGE_READY = 'ready';
    public const MONTAGE_FAILED = 'failed';
    /** The staged guide (retours d'essai du 10/11): its pages rendered by Chromium, waited for, done, or given up. */
    public const RENDER_PENDING = 'pending';
    public const RENDER_READY = 'ready';
    public const RENDER_FAILED = 'failed';
    /** Replay review lifecycle (Lot 8): null = active/published; pending_validation = draft awaiting creator OK. */
    public const REVIEW_PENDING = 'pending_validation';
    public const REVIEW_REJECTED = 'rejected';
    public const REVIEW_ARCHIVED = 'archived';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: TrainingRequestEntity::class)]
    #[ORM\JoinColumn(name: 'training_request_id', nullable: false, onDelete: 'CASCADE')]
    private TrainingRequestEntity $trainingRequest;

    #[ORM\OneToOne(targetEntity: AgentRunEntity::class)]
    #[ORM\JoinColumn(name: 'agent_run_id', nullable: true, unique: true, onDelete: 'CASCADE')]
    private ?AgentRunEntity $run = null;

    /** The version that was filmed: its steps name the chapters. */
    #[ORM\ManyToOne(targetEntity: TrainingScenarioEntity::class)]
    #[ORM\JoinColumn(name: 'training_request_scenario_id', nullable: true, onDelete: 'SET NULL')]
    private ?TrainingScenarioEntity $scenario;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $status = self::UPLOADING;

    #[ORM\Column(name: 'upload_id', type: Types::STRING, length: 255, nullable: true)]
    private ?string $uploadId = null;

    #[ORM\Column(type: Types::BIGINT)]
    private string $size;

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $sha256;

    #[ORM\Column(name: 'duration_ms', type: Types::INTEGER)]
    private int $durationMs;

    /** @var list<array{step:int,start_ms:int,end_ms:int,click_ms?:int}> */
    #[ORM\Column(type: Types::JSON)]
    private array $chapters;

    /** @var array<string,mixed> What the worker made: renditions, poster, thumbnails. */
    #[ORM\Column(type: Types::JSON)]
    private array $output = [];

    /**
     * The voice-over: the provider, the voice, and one WAV track per part
     * (introduction, each step with a comment, conclusion) with its length.
     *
     * @var array<string,mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $narration = null;

    /** The AES-128 key of the segments, encrypted by the platform. */
    #[ORM\Column(type: Types::STRING, length: 16, nullable: true)]
    private ?string $montage = null;

    #[ORM\Column(type: Types::STRING, length: 16, nullable: true)]
    private ?string $render = null;

    /** The preview of a retouch (23/11): pending, ready or failed; its images are in `narration.preview`. */
    #[ORM\Column(type: Types::STRING, length: 16, nullable: true)]
    private ?string $retouch = null;

    /**
     * What the workstation captured at each step, by its number: the screen before and after (file names under
     * `hls/`), the point clicked (fractions of that screen), how much the screen changed.
     *
     * @var array<string,array<string,mixed>>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $steps = null;

    /**
     * How the guide is presented: the layouts the creator chose (`chosen`, by step), the number of the latest
     * rendering (`version`) and the files it made (`documents`).
     *
     * @var array<string,mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $presentation = null;

    /**
     * Lot 13, PR 13.1: Auto-generated DemoBox Mirror N1 interactive simulation manifest
     * (regenerated automatically on Lot 8 chapter replays).
     *
     * @var array<string,mixed>|null
     */
    #[ORM\Column(name: 'simulation_manifest', type: Types::JSON, nullable: true)]
    private ?array $simulationManifest = null;

    #[ORM\Column(name: 'hls_key', type: Types::TEXT, nullable: true)]
    private ?string $hlsKey = null;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $attempts = 0;

    #[ORM\Column(name: 'failure_reason', type: Types::STRING, length: 500, nullable: true)]
    private ?string $failureReason = null;

    /** Software version recorded when this video was filmed or validated (Lot 8). */
    #[ORM\Column(name: 'software_version', type: Types::STRING, length: 64, nullable: true)]
    private ?string $softwareVersion = null;

    /** Null for normal published assets; `pending_validation`, `rejected`, or `archived` for Lot 8 revisions. */
    #[ORM\Column(name: 'review_status', type: Types::STRING, length: 24, nullable: true)]
    private ?string $reviewStatus = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    /** When the work under way was asked: the time the creator sees pass. A new try does not reset it. */
    #[ORM\Column(name: 'working_since', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $workingSince = null;

    #[ORM\Column(name: 'ready_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $readyAt = null;

    /** @param list<array{step:int,start_ms:int,end_ms:int,click_ms?:int}> $chapters */
    public function __construct(?AgentRunEntity $run, int $size, string $sha256, int $durationMs, array $chapters, ?TrainingRequestEntity $request = null)
    {
        $this->id = new Id();
        $this->run = $run;
        $this->trainingRequest = $run !== null ? $run->getTrainingRequest() : ($request ?? throw new \InvalidArgumentException('A media asset belongs to a run or a training request.'));
        $this->workspace = $this->trainingRequest->getWorkspace();
        $this->scenario = $this->trainingRequest->getCurrentScenario();
        $this->size = (string) $size;
        $this->sha256 = strtolower($sha256);
        $this->durationMs = $durationMs;
        $this->chapters = $chapters;
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
        $this->workingSince = $this->createdAt;
    }

    /**
     * A 2D animated lesson rendered on the server by HyperFrames (PR 3): no workstation run, no upload.
     *
     * @param list<array{step:int,start_ms:int,end_ms:int}> $chapters
     */
    public static function for2d(TrainingRequestEntity $request, int $durationMs, array $chapters): self
    {
        return new self(null, 0, str_repeat('0', 64), $durationMs, $chapters, $request);
    }

    /**
     * Lot 13, PR 13.1: A Cloud Capture Web recording (`demo-browser`): no Windows workstation run,
     * video + before-action screenshots uploaded directly under `media/{workspaceId}/cloud-captures/`.
     *
     * @param list<array{step:int,start_ms:int,end_ms:int,click_ms?:int}> $chapters
     * @param array<string,mixed> $output
     */
    public static function forCloud(
        TrainingRequestEntity $request,
        int $size,
        int $durationMs,
        array $chapters,
        array $output,
        ?string $sha256 = null,
        bool $needsProcessing = false,
    ): self {
        $validSha = is_string($sha256) && preg_match('/^[0-9a-f]{64}$/i', $sha256) === 1
            ? strtolower($sha256)
            : str_repeat('0', 64);
        $asset = new self(null, max(0, $size), $validSha, max(1, $durationMs), $chapters, $request);
        $asset->uploaded();
        if (!$needsProcessing) {
            $asset->ready($output, '', max(1, $durationMs));
        }

        return $asset;
    }

    public function is2d(): bool
    {
        return is_array($this->narration['composition'] ?? null)
            || $this->trainingRequest->getSoftware() === TrainingSoftware::ANIMATION_2D;
    }

    public function isIngested(): bool
    {
        return $this->trainingRequest->getSoftware() === TrainingSoftware::INGESTED_VIDEO;
    }

    /**
     * A film made by the film studio (film-studio/): it waits as `uploading` until the studio sends its MP4,
     * then is prepared like any video. What was asked and what the studio said live in `narration.film`.
     */
    public function isFilm(): bool
    {
        return is_array($this->narration['film'] ?? null);
    }

    /** A new stage of a film (its scenario to write, then the film to make): its own tries, counted from zero. */
    public function resetTries(): void
    {
        $this->attempts = 0;
        $this->touch();
    }

    /** The studio sent the film to `sourceKey()`: the media worker takes it from here, with its own tries. */
    public function filmDelivered(int $size, string $sha256, int $durationMs): void
    {
        $this->size = (string) $size;
        $this->sha256 = strtolower($sha256);
        $this->durationMs = $durationMs;
        $this->chapters = [['step' => 1, 'start_ms' => 0, 'end_ms' => $durationMs]];
        $this->status = self::PROCESSING;
        $this->attempts = 0;
        $this->begin();
    }

    /** @param list<array{step:int,start_ms:int,end_ms:int}> $chapters */
    public function update2dPlan(int $durationMs, array $chapters): void
    {
        $this->durationMs = $durationMs;
        $this->chapters = $chapters;
        $this->touch();
    }

    public function queue2dRender(): void
    {
        if ($this->status !== self::READY) {
            $this->status = self::PROCESSING;
        }
        $this->montage = self::MONTAGE_PENDING;
        $this->attempts = 0;
        $this->failureReason = null;
        $this->begin();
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

    public function getRun(): ?AgentRunEntity
    {
        return $this->run;
    }

    public function getScenario(): ?TrainingScenarioEntity
    {
        return $this->scenario;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getUploadId(): ?string
    {
        return $this->uploadId;
    }

    public function getSize(): int
    {
        return (int) $this->size;
    }

    public function getSha256(): string
    {
        return $this->sha256;
    }

    public function getDurationMs(): int
    {
        return $this->durationMs;
    }

    /** @return list<array{step:int,start_ms:int,end_ms:int,click_ms?:int}> */
    public function getChapters(): array
    {
        return $this->chapters;
    }

    /** @return array<string,mixed> */
    public function getOutput(): array
    {
        return $this->output;
    }

    /** @return array<string,mixed>|null */
    public function getNarration(): ?array
    {
        return $this->narration;
    }

    /** @param array<string,mixed> $narration */
    public function narrate(array $narration): void
    {
        $this->narration = $narration;
        $this->touch();
    }

    public function getMontage(): ?string
    {
        return $this->montage;
    }

    /** A ready video waits for its montage: new tries, counted from zero. */
    public function queueMontage(): void
    {
        $this->montage = self::MONTAGE_PENDING;
        $this->attempts = 0;
        $this->failureReason = null;
        $this->begin();
    }

    /**
     * The montage made: its playlists, key, length and chapters replace the
     * filmed ones; the source stays, for the next montage.
     *
     * @param array<string,mixed> $output
     * @param list<array{step:int,start_ms:int,end_ms:int,click_ms?:int}> $chapters
     */
    public function remount(array $output, string $encryptedKey, int $durationMs, array $chapters): void
    {
        $this->output = $output;
        $this->hlsKey = $encryptedKey;
        $this->durationMs = $durationMs;
        $this->chapters = $chapters;
        $this->montage = self::MONTAGE_READY;
        $this->touch();
    }

    /** No montage after the last try: the video stays as it was filmed, without voice. */
    public function montageFailed(string $reason): void
    {
        $this->montage = self::MONTAGE_FAILED;
        $this->failureReason = mb_substr($reason, 0, 500);
        $this->touch();
    }

    public function getRetouch(): ?string
    {
        return $this->retouch;
    }

    /** A preview to make, before the montage: it goes first, in a few seconds. New tries, counted from zero. */
    public function queueRetouch(): void
    {
        $this->retouch = self::RENDER_PENDING;
        $this->attempts = 0;
        $this->begin();
    }

    /**
     * @param array<string,mixed> $images by kind (title, caption, frames)
     * @param array<string,mixed>|null $qa automated visual/DOM/3D QA report
     */
    public function retouched(int $version, array $images, ?array $qa = null): void
    {
        $preview = ['version' => $version, 'images' => $images];
        if ($qa !== null) {
            $preview['qa'] = $qa;
        }
        $this->narration = ['preview' => $preview] + ($this->narration ?? []);
        $this->retouch = self::RENDER_READY;
        // A montage or a rendering waiting behind the preview gets its own tries.
        $this->attempts = 0;
        $this->touch();
    }

    public function retouchFailed(): void
    {
        $this->retouch = self::RENDER_FAILED;
        $this->attempts = 0;
        $this->touch();
    }

    public function getRender(): ?string
    {
        return $this->render;
    }

    /** @return array<string,array<string,mixed>>|null */
    public function getSteps(): ?array
    {
        return $this->steps;
    }

    /** @return array<string,mixed>|null */
    public function getSimulationManifest(): ?array
    {
        return $this->simulationManifest;
    }

    /** @param array<string,mixed>|null $manifest */
    public function storeSimulationManifest(?array $manifest): void
    {
        $this->simulationManifest = $manifest;
        $this->updatedAt = new DateTimeImmutable();
    }

    /** @param array<string,array<string,mixed>> $steps */
    public function captured(array $steps): void
    {
        $this->steps = $steps;
    }

    /** @return array<string,mixed> */
    public function getPresentation(): array
    {
        return $this->presentation ?? [];
    }

    /** @param array<string,string> $chosen The layouts the creator forced, by step. */
    public function choose(array $chosen): void
    {
        $this->presentation = ['chosen' => $chosen] + $this->getPresentation();
    }

    /**
     * The guide to render again: after the video, a montage, a new style or a new layout. Never while a montage
     * waits: the rendering follows it. New tries, counted from zero.
     */
    public function queueRender(): void
    {
        $this->render = self::RENDER_PENDING;
        if ($this->montage !== self::MONTAGE_PENDING) {
            $this->attempts = 0;
        }
        $this->begin();
    }

    /** @param array<string,mixed> $documents what the rendering made, by kind */
    public function rendered(int $version, array $documents): void
    {
        $this->presentation = ['version' => $version, 'documents' => $documents] + $this->getPresentation();
        $this->render = self::RENDER_READY;
        $this->touch();
    }

    /** No rendering after the last try: the guide stays as the platform draws it. */
    public function renderFailed(): void
    {
        $this->render = self::RENDER_FAILED;
        $this->touch();
    }

    public function getHlsKey(): ?string
    {
        return $this->hlsKey;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function getFailureReason(): ?string
    {
        return $this->failureReason;
    }

    public function getSoftwareVersion(): ?string
    {
        return $this->softwareVersion;
    }

    public function tagSoftwareVersion(?string $version): void
    {
        $clean = $version === null ? null : trim($version);
        $this->softwareVersion = $clean === '' || $clean === null ? null : mb_substr($clean, 0, 64);
        $this->touch();
    }

    public function getReviewStatus(): ?string
    {
        return $this->reviewStatus;
    }

    /** True for any revision not currently published as the default active video (pending, rejected, archived). */
    public function isCandidate(): bool
    {
        return $this->reviewStatus !== null;
    }

    public function isPendingValidation(): bool
    {
        return $this->reviewStatus === self::REVIEW_PENDING;
    }

    public function markPendingValidation(): void
    {
        $this->reviewStatus = self::REVIEW_PENDING;
        $this->touch();
    }

    public function publishCandidate(): void
    {
        $this->reviewStatus = null;
        $this->touch();
    }

    public function rejectCandidate(): void
    {
        $this->reviewStatus = self::REVIEW_REJECTED;
        $this->touch();
    }

    public function archiveVersion(): void
    {
        $this->reviewStatus = self::REVIEW_ARCHIVED;
        $this->touch();
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function getWorkingSince(): ?DateTimeInterface
    {
        return $this->workingSince;
    }

    public function getReadyAt(): ?DateTimeInterface
    {
        return $this->readyAt;
    }

    /** Where everything of this video lives in the bucket. */
    public function prefix(): string
    {
        return "media/{$this->workspace->getId()}/{$this->id}/";
    }

    public function sourceKey(): string
    {
        return $this->prefix() . 'source.mp4';
    }

    /** Optional OpenScreen v2 cursor telemetry sidecar (`source.mp4.cursor.json`) for server-side OpenScreen rendering. */
    public function cursorKey(): string
    {
        return $this->prefix() . 'source.mp4.cursor.json';
    }

    /** Updates the source master's size and SHA-256 after server-side OpenScreen compositing replaces `source.mp4`. */
    public function replaceSource(int $size, string $sha256): void
    {
        if ($size > 0) {
            $this->size = (string) $size;
        }
        if (preg_match('/\A[0-9a-f]{64}\z/i', $sha256) === 1) {
            $this->sha256 = strtolower($sha256);
        }
        $this->touch();
    }

    public function startUpload(string $uploadId): void
    {
        $this->uploadId = $uploadId;
        $this->touch();
    }

    public function uploaded(): void
    {
        $this->status = self::PROCESSING;
        $this->uploadId = null;
        $this->begin();
    }

    /** Taken by the worker; counted, so that a video that keeps failing stops. */
    public function claim(): void
    {
        $this->attempts++;
        $this->touch();
    }

    /** @param array<string,mixed> $output */
    public function ready(array $output, string $encryptedKey, int $durationMs): void
    {
        $this->status = self::READY;
        $this->output = $output;
        $this->hlsKey = $encryptedKey;
        $this->durationMs = $durationMs;
        $this->failureReason = null;
        $this->readyAt = new DateTimeImmutable();
        $this->touch();
    }

    /**
     * Completes an incremental chapter splice (Lot 8, PR 2): replaces metadata with the spliced master
     * and recalculated chapters while keeping `reviewStatus` intact (`pending_validation`).
     *
     * @param array<string,mixed> $output
     * @param list<array{step:int,start_ms:int,end_ms:int,click_ms?:int}> $chapters
     */
    public function spliced(
        array $output,
        string $encryptedKey,
        int $durationMs,
        array $chapters,
        ?int $mergedSize = null,
        ?string $mergedSha256 = null,
    ): void {
        if ($mergedSize !== null && $mergedSize > 0) {
            $this->size = (string) $mergedSize;
        }
        if ($mergedSha256 !== null && preg_match('/\A[0-9a-f]{64}\z/i', $mergedSha256) === 1) {
            $this->sha256 = strtolower($mergedSha256);
        }
        $this->chapters = $chapters;
        $this->ready($output, $encryptedKey, $durationMs);
    }

    public function fail(string $reason): void
    {
        $this->status = self::FAILED;
        if ($this->montage === self::MONTAGE_PENDING) {
            $this->montage = self::MONTAGE_FAILED;
        }
        $this->failureReason = mb_substr($reason, 0, 500);
        $this->touch();
    }

    private function touch(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }

    /** New work asked for this video. */
    private function begin(): void
    {
        $this->touch();
        $this->workingSince = $this->updatedAt;
    }
}
