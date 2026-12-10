<?php

declare(strict_types=1);

namespace Assistant\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 16, PR 16.1: Deterministic step signature used by `CopilotResolver` to match a user's
 * live context (normalized URL / DOM selector or desktop process / window title) without
 * requiring screenshots, while tracking C6 per-step hits and friction counts.
 */
#[ORM\Entity]
#[ORM\Table(name: 'copilot_step_signature')]
#[ORM\Index(name: 'idx_copilot_sig_ws_channel', columns: ['workspace_id', 'channel'])]
#[ORM\Index(name: 'idx_copilot_sig_ws_host', columns: ['workspace_id', 'url_host'])]
#[ORM\Index(name: 'idx_copilot_sig_ws_proc', columns: ['workspace_id', 'process_name'])]
class CopilotStepSignatureEntity implements WorkspaceScoped
{
    public const CHANNEL_WEB = 'web';
    public const CHANNEL_DESKTOP = 'desktop';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\Column(name: 'training_request_id', type: 'uuid_binary', nullable: true)]
    private ?string $trainingRequestId = null;

    #[ORM\Column(name: 'course_id', type: 'uuid_binary', nullable: true)]
    private ?string $courseId = null;

    #[ORM\Column(name: 'step_index', type: Types::INTEGER, options: ['default' => 1])]
    private int $stepIndex;

    #[ORM\Column(name: 'step_label', type: Types::STRING, length: 255)]
    private string $stepLabel;

    #[ORM\Column(type: Types::TEXT, length: 65535)]
    private string $instruction;

    #[ORM\Column(type: Types::STRING, length: 16, options: ['default' => 'web'])]
    private string $channel;

    #[ORM\Column(name: 'url_host', type: Types::STRING, length: 191, nullable: true)]
    private ?string $urlHost = null;

    #[ORM\Column(name: 'url_path_pattern', type: Types::STRING, length: 255, nullable: true)]
    private ?string $urlPathPattern = null;

    #[ORM\Column(name: 'process_name', type: Types::STRING, length: 120, nullable: true)]
    private ?string $processName = null;

    #[ORM\Column(name: 'window_title_pattern', type: Types::STRING, length: 255, nullable: true)]
    private ?string $windowTitlePattern = null;

    #[ORM\Column(name: 'dom_selector', type: Types::STRING, length: 400, nullable: true)]
    private ?string $domSelector = null;

    #[ORM\Column(name: 'hits_count', type: Types::INTEGER, options: ['default' => 0])]
    private int $hitsCount = 0;

    #[ORM\Column(name: 'friction_count', type: Types::INTEGER, options: ['default' => 0])]
    private int $frictionCount = 0;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    public function __construct(
        WorkspaceEntity $workspace,
        int $stepIndex,
        string $stepLabel,
        string $instruction,
        string $channel = self::CHANNEL_WEB,
        ?string $urlHost = null,
        ?string $urlPathPattern = null,
        ?string $processName = null,
        ?string $windowTitlePattern = null,
        ?string $domSelector = null,
        ?string $trainingRequestId = null,
        ?string $courseId = null,
    ) {
        $now = new DateTimeImmutable();
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->stepIndex = max(1, $stepIndex);
        $this->stepLabel = mb_substr(trim($stepLabel), 0, 255);
        $this->instruction = trim($instruction);
        $this->channel = $channel === self::CHANNEL_DESKTOP ? self::CHANNEL_DESKTOP : self::CHANNEL_WEB;
        $this->urlHost = $urlHost !== null && trim($urlHost) !== '' ? mb_substr(strtolower(trim($urlHost)), 0, 191) : null;
        $this->urlPathPattern = $urlPathPattern !== null && trim($urlPathPattern) !== '' ? mb_substr(trim($urlPathPattern), 0, 255) : null;
        $this->processName = $processName !== null && trim($processName) !== '' ? mb_substr(strtolower(trim($processName)), 0, 120) : null;
        $this->windowTitlePattern = $windowTitlePattern !== null && trim($windowTitlePattern) !== '' ? mb_substr(trim($windowTitlePattern), 0, 255) : null;
        $this->domSelector = $domSelector !== null && trim($domSelector) !== '' ? mb_substr(trim($domSelector), 0, 400) : null;
        $this->trainingRequestId = $trainingRequestId;
        $this->courseId = $courseId;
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

    public function getTrainingRequestId(): ?string
    {
        return $this->trainingRequestId;
    }

    public function getCourseId(): ?string
    {
        return $this->courseId;
    }

    public function getStepIndex(): int
    {
        return $this->stepIndex;
    }

    public function getStepLabel(): string
    {
        return $this->stepLabel;
    }

    public function getInstruction(): string
    {
        return $this->instruction;
    }

    public function getChannel(): string
    {
        return $this->channel;
    }

    public function getUrlHost(): ?string
    {
        return $this->urlHost;
    }

    public function getUrlPathPattern(): ?string
    {
        return $this->urlPathPattern;
    }

    public function getProcessName(): ?string
    {
        return $this->processName;
    }

    public function getWindowTitlePattern(): ?string
    {
        return $this->windowTitlePattern;
    }

    public function getDomSelector(): ?string
    {
        return $this->domSelector;
    }

    public function getHitsCount(): int
    {
        return $this->hitsCount;
    }

    public function getFrictionCount(): int
    {
        return $this->frictionCount;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function recordHit(bool $stuck = false): void
    {
        $this->hitsCount++;
        if ($stuck) {
            $this->frictionCount++;
        }
        $this->updatedAt = new DateTimeImmutable();
    }

    public function recordFriction(): void
    {
        $this->frictionCount++;
        if ($this->hitsCount < $this->frictionCount) {
            $this->hitsCount = $this->frictionCount;
        }
        $this->updatedAt = new DateTimeImmutable();
    }
}
