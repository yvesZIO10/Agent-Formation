<?php

declare(strict_types=1);

namespace Conversation\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * An asynchronous video watching & analysis job triggered from Creator Chat.
 * Decouples the video vision provider (OpenAI Responses `video_read`, OpenRouter, Anthropic)
 * from the HTTP chat turn so long videos and persistent reasoning jobs survive restarts cleanly.
 */
#[ORM\Entity]
#[ORM\Table(name: 'video_vision_job')]
#[ORM\Index(name: 'idx_vvj_status_updated', columns: ['status', 'updated_at'])]
class VideoVisionJobEntity implements WorkspaceScoped
{
    public const MODE_TRAINING = 'training';
    public const MODE_REFERENCE = 'reference';
    public const MODE_ANALYZE = 'analyze';
    public const MODE_QA = 'qa';
    public const MODES = [self::MODE_TRAINING, self::MODE_REFERENCE, self::MODE_ANALYZE, self::MODE_QA];

    public const STATUS_QUEUED = 'queued';
    public const STATUS_UPLOADING = 'uploading';
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const ACTIVE_STATUSES = [self::STATUS_QUEUED, self::STATUS_UPLOADING, self::STATUS_RUNNING];

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: ConversationEntity::class)]
    #[ORM\JoinColumn(name: 'conversation_id', nullable: false, onDelete: 'CASCADE')]
    private ConversationEntity $conversation;

    #[ORM\ManyToOne(targetEntity: ConversationAttachmentEntity::class)]
    #[ORM\JoinColumn(name: 'attachment_id', nullable: false, onDelete: 'CASCADE')]
    private ConversationAttachmentEntity $attachment;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'requested_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $requestedBy = null;

    #[ORM\Column(type: Types::STRING, length: 24)]
    private string $mode = self::MODE_TRAINING;

    #[ORM\Column(type: Types::STRING, length: 24)]
    private string $provider = 'openai';

    #[ORM\Column(type: Types::STRING, length: 120)]
    private string $model;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $execution = 'server';

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $persistent = false;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $instructions = null;

    #[ORM\Column(type: Types::STRING, length: 24)]
    private string $status = self::STATUS_QUEUED;

    #[ORM\Column(name: 'provider_file_id', type: Types::STRING, length: 160, nullable: true)]
    private ?string $providerFileId = null;

    #[ORM\Column(name: 'provider_response_id', type: Types::STRING, length: 160, nullable: true)]
    private ?string $providerResponseId = null;

    #[ORM\Column(name: 'progress_label', type: Types::STRING, length: 200, nullable: true)]
    private ?string $progressLabel = null;

    #[ORM\Column(name: 'duration_ms', type: Types::INTEGER, nullable: true)]
    private ?int $durationMs = null;

    /** @var array<string,mixed>|null */
    #[ORM\Column(name: 'facts_json', type: Types::JSON, nullable: true)]
    private ?array $factsJson = null;

    #[ORM\Column(name: 'result_json', type: Types::TEXT, nullable: true)]
    private ?string $resultJson = null;

    #[ORM\Column(name: 'result_markdown', type: Types::TEXT, nullable: true)]
    private ?string $resultMarkdown = null;

    #[ORM\Column(name: 'asset_id', type: 'uuid_binary', nullable: true)]
    private ?\Ramsey\Uuid\UuidInterface $assetId = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $error = null;

    #[ORM\Column(name: 'credits_charged', type: Types::DECIMAL, precision: 14, scale: 6)]
    private string $creditsCharged = '0.000000';

    #[ORM\Column(type: Types::SMALLINT)]
    private int $attempts = 0;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'started_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $startedAt = null;

    #[ORM\Column(name: 'completed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $completedAt = null;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    public function __construct(
        ConversationEntity $conversation,
        ConversationAttachmentEntity $attachment,
        ?UserEntity $requestedBy,
        string $mode,
        string $provider,
        string $model,
        string $execution = 'server',
        bool $persistent = false,
        ?string $instructions = null,
    ) {
        $now = new DateTimeImmutable();
        $this->id = new Id();
        $this->workspace = $conversation->getWorkspace();
        $this->conversation = $conversation;
        $this->attachment = $attachment;
        $this->requestedBy = $requestedBy;
        $this->mode = in_array($mode, self::MODES, true) ? $mode : self::MODE_TRAINING;
        $this->provider = mb_substr(trim($provider), 0, 24) ?: 'openai';
        $this->model = mb_substr(trim($model), 0, 120);
        $this->execution = $execution === 'client' ? 'client' : 'server';
        $this->persistent = $persistent;
        $this->instructions = $instructions !== null && trim($instructions) !== '' ? trim($instructions) : null;
        $this->status = self::STATUS_QUEUED;
        $this->progressLabel = 'En file d’attente pour le visionnage…';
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

    public function getConversation(): ConversationEntity
    {
        return $this->conversation;
    }

    public function getAttachment(): ConversationAttachmentEntity
    {
        return $this->attachment;
    }

    public function getRequestedBy(): ?UserEntity
    {
        return $this->requestedBy;
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function getExecution(): string
    {
        return $this->execution;
    }

    public function isPersistent(): bool
    {
        return $this->persistent;
    }

    public function setPersistent(bool $persistent): void
    {
        $this->persistent = $persistent;
        $this->touch();
    }

    public function getInstructions(): ?string
    {
        return $this->instructions;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    public function getProviderFileId(): ?string
    {
        return $this->providerFileId;
    }

    public function getProviderResponseId(): ?string
    {
        return $this->providerResponseId;
    }

    public function getProgressLabel(): ?string
    {
        return $this->progressLabel;
    }

    public function getDurationMs(): ?int
    {
        return $this->durationMs;
    }

    /** @return array<string,mixed>|null */
    public function getFacts(): ?array
    {
        return $this->factsJson;
    }

    /** @return array<string,mixed>|null */
    public function getStructuredResult(): ?array
    {
        if ($this->resultJson === null || $this->resultJson === '') {
            return null;
        }
        $decoded = json_decode($this->resultJson, true);

        return is_array($decoded) ? $decoded : null;
    }

    public function getResultMarkdown(): ?string
    {
        return $this->resultMarkdown;
    }

    public function getAssetId(): ?string
    {
        return $this->assetId?->toString();
    }

    public function linkAsset(Id $assetId): void
    {
        $this->assetId = $assetId->getValue();
        $this->touch();
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function getCreditsCharged(): float
    {
        return (float) $this->creditsCharged;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getStartedAt(): ?DateTimeInterface
    {
        return $this->startedAt;
    }

    public function getCompletedAt(): ?DateTimeInterface
    {
        return $this->completedAt;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }

    /** @param array<string,mixed>|null $facts */
    public function markUploading(?string $label = null, ?array $facts = null, ?int $durationMs = null): void
    {
        $this->status = self::STATUS_UPLOADING;
        $this->startedAt ??= new DateTimeImmutable();
        if ($label !== null) {
            $this->progressLabel = mb_substr($label, 0, 200);
        }
        if ($facts !== null) {
            $this->factsJson = $facts;
        }
        if ($durationMs !== null) {
            $this->durationMs = $durationMs;
        }
        $this->touch();
    }

    public function markRunning(?string $responseId = null, ?string $fileId = null, ?string $label = null): void
    {
        $this->status = self::STATUS_RUNNING;
        $this->startedAt ??= new DateTimeImmutable();
        if ($responseId !== null && $responseId !== '') {
            $this->providerResponseId = mb_substr($responseId, 0, 160);
        }
        if ($fileId !== null && $fileId !== '') {
            $this->providerFileId = mb_substr($fileId, 0, 160);
        }
        if ($label !== null) {
            $this->progressLabel = mb_substr($label, 0, 200);
        }
        $this->touch();
    }

    public function clearProviderFileId(): void
    {
        $this->providerFileId = null;
        $this->touch();
    }

    /** @param array<string,mixed>|null $structured */
    public function markCompleted(?array $structured, string $markdown, float $creditsCharged = 0.0): void
    {
        $this->status = self::STATUS_COMPLETED;
        $this->resultJson = $structured === null ? null : json_encode($structured, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->resultMarkdown = $markdown;
        $this->creditsCharged = number_format(max(0.0, $creditsCharged), 6, '.', '');
        $this->progressLabel = 'Analyse vidéo terminée.';
        $this->error = null;
        $this->completedAt = new DateTimeImmutable();
        $this->touch();
    }

    public function markMediaUnavailable(string $reason): void
    {
        $this->error = $reason;
        $this->touch();
    }

    public function markFailed(string $error): void
    {
        $this->status = self::STATUS_FAILED;
        $this->error = mb_substr(trim($error), 0, 4000);
        $this->progressLabel = 'Échec du visionnage.';
        $this->completedAt = new DateTimeImmutable();
        $this->touch();
    }

    /** @return array<string,mixed> */
    public function toView(): array
    {
        $structured = $this->getStructuredResult();

        return [
            'id' => (string) $this->id,
            'attachment_id' => (string) $this->attachment->getId(),
            'attachment_name' => $this->attachment->getName(),
            'mode' => $this->mode,
            'status' => $this->status,
            'persistent' => $this->persistent,
            'progress_label' => $this->progressLabel,
            'duration_ms' => $this->durationMs,
            'steps_count' => is_array($structured['steps'] ?? null)
                ? count($structured['steps'])
                : (is_array($structured['timeline'] ?? null) ? count($structured['timeline']) : null),
            'warnings_count' => is_array($structured['errors_and_pitfalls'] ?? null)
                ? count($structured['errors_and_pitfalls'])
                : (is_array($structured['findings'] ?? null)
                    ? count($structured['findings'])
                    : (is_array($structured['issues'] ?? null) ? count($structured['issues']) : null)),
            'audio_cues_count' => is_array($structured['audio_highlights'] ?? null) ? count($structured['audio_highlights']) : null,
            'quiz_count' => is_array($structured['quiz'] ?? null) ? count($structured['quiz']) : null,
            'qa_score' => is_numeric($structured['overall_score'] ?? null) ? (int) $structured['overall_score'] : null,
            'qa_verdict' => is_string($structured['verdict'] ?? null) ? $structured['verdict'] : null,
            'asset_id' => $this->getAssetId(),
            'credits_charged' => (float) $this->creditsCharged,
            'attempts' => $this->attempts,
            'media_status' => $this->mode !== self::MODE_TRAINING ? null
                : ($this->getAssetId() !== null ? 'linked' : ($this->error !== null ? 'unavailable' : 'waiting')),
            'error' => $this->error,
            'created_at' => $this->createdAt->format(DateTimeInterface::ATOM),
            'updated_at' => $this->updatedAt->format(DateTimeInterface::ATOM),
            'completed_at' => $this->completedAt?->format(DateTimeInterface::ATOM),
        ];
    }

    private function touch(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }
}
