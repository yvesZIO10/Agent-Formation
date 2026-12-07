<?php

declare(strict_types=1);

namespace Agent\Domain\Entities;

use Agent\Domain\ValueObjects\AgentRunKind;
use Agent\Domain\ValueObjects\AgentRunStatus;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * One piece of agent work and what it cost (C12). Tokens and cost are written
 * by {@see \Agent\Application\RunUsage} only, from what Anthropic reports: the
 * agent cannot state them. Integers, in micro-dollars for the cost.
 */
#[ORM\Entity]
#[ORM\Table(name: 'agent_run')]
#[ORM\Index(columns: ['workspace_id', 'started_at'])]
class AgentRunEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: WorkstationEntity::class)]
    #[ORM\JoinColumn(name: 'workstation_id', nullable: false, onDelete: 'CASCADE')]
    private WorkstationEntity $workstation;

    #[ORM\ManyToOne(targetEntity: TrainingRequestEntity::class)]
    #[ORM\JoinColumn(name: 'training_request_id', nullable: false, onDelete: 'CASCADE')]
    private TrainingRequestEntity $trainingRequest;

    #[ORM\Column(type: Types::STRING, enumType: AgentRunKind::class, length: 16)]
    private AgentRunKind $kind;

    #[ORM\Column(type: Types::STRING, enumType: AgentRunStatus::class, length: 16)]
    private AgentRunStatus $status = AgentRunStatus::RUNNING;

    #[ORM\Column(name: 'started_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $startedAt;

    #[ORM\Column(name: 'finished_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $finishedAt = null;

    #[ORM\Column(name: 'duration_seconds', type: Types::INTEGER, nullable: true)]
    private ?int $durationSeconds = null;

    #[ORM\Column(name: 'input_tokens', type: Types::BIGINT, options: ['default' => 0])]
    private int|string $inputTokens = 0;

    #[ORM\Column(name: 'output_tokens', type: Types::BIGINT, options: ['default' => 0])]
    private int|string $outputTokens = 0;

    #[ORM\Column(name: 'cache_read_tokens', type: Types::BIGINT, options: ['default' => 0])]
    private int|string $cacheReadTokens = 0;

    #[ORM\Column(name: 'cache_write_tokens', type: Types::BIGINT, options: ['default' => 0])]
    private int|string $cacheWriteTokens = 0;

    #[ORM\Column(name: 'cost_micro_usd', type: Types::BIGINT, options: ['default' => 0])]
    private int|string $costMicroUsd = 0;

    public function __construct(WorkstationEntity $workstation, TrainingRequestEntity $request, AgentRunKind $kind)
    {
        $this->id = new Id();
        $this->workspace = $workstation->getWorkspace();
        $this->workstation = $workstation;
        $this->trainingRequest = $request;
        $this->kind = $kind;
        $this->startedAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkstation(): WorkstationEntity
    {
        return $this->workstation;
    }

    public function getTrainingRequest(): TrainingRequestEntity
    {
        return $this->trainingRequest;
    }

    public function getKind(): AgentRunKind
    {
        return $this->kind;
    }

    public function getStatus(): AgentRunStatus
    {
        return $this->status;
    }

    public function isRunning(): bool
    {
        return in_array($this->status, [AgentRunStatus::RUNNING, AgentRunStatus::PAUSED], true);
    }

    public function isPaused(): bool
    {
        return $this->status === AgentRunStatus::PAUSED;
    }

    public function pause(): void
    {
        $this->status = AgentRunStatus::PAUSED;
    }

    public function resume(): void
    {
        $this->status = AgentRunStatus::RUNNING;
    }

    public function getDurationSeconds(): ?int
    {
        return $this->durationSeconds;
    }

    public function finish(AgentRunStatus $status, ?string $reason = null): void
    {
        $now = new DateTimeImmutable();
        $this->status = $status;
        $this->finishedAt = $now;
        $this->durationSeconds = $now->getTimestamp() - $this->startedAt->getTimestamp();
        $this->trainingRequest->runEnded($status, $reason);
    }
}
