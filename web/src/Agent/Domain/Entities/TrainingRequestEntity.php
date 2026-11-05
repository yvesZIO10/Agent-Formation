<?php

declare(strict_types=1);

namespace Agent\Domain\Entities;

use Agent\Domain\ValueObjects\AgentRunStatus;
use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Agent\Domain\ValueObjects\TrainingSoftware;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What a creator asks for, and the scenario the agent answers with. The
 * scenario is the agent's own JSON: the platform stores and shows it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'training_request')]
#[ORM\Index(columns: ['workspace_id', 'status'])]
class TrainingRequestEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'requested_by_id', onDelete: 'SET NULL')]
    private ?UserEntity $requestedBy;

    #[ORM\Column(type: Types::TEXT)]
    private string $prompt;

    #[ORM\Column(type: Types::STRING, enumType: TrainingSoftware::class, length: 16)]
    private TrainingSoftware $software;

    /** The page the browser opens, for `TrainingSoftware::WEB` only. */
    #[ORM\Column(type: Types::STRING, length: 2048, nullable: true)]
    private ?string $url;

    #[ORM\Column(type: Types::STRING, enumType: TrainingRequestStatus::class, length: 16)]
    private TrainingRequestStatus $status = TrainingRequestStatus::SUBMITTED;

    /** @var array<mixed>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $scenario = null;

    /** Why the agent gave up, in its own words, for the person who asked. */
    #[ORM\Column(name: 'failure_reason', type: Types::STRING, length: 500, nullable: true)]
    private ?string $failureReason = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $requestedBy,
        string $prompt,
        TrainingSoftware $software = TrainingSoftware::WORD,
        ?string $url = null,
    ) {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->requestedBy = $requestedBy;
        $this->prompt = $prompt;
        $this->software = $software;
        $this->url = $software === TrainingSoftware::WEB ? $url : null;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getSoftware(): TrainingSoftware
    {
        return $this->software;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getPrompt(): string
    {
        return $this->prompt;
    }

    public function getStatus(): TrainingRequestStatus
    {
        return $this->status;
    }

    /** @return array<mixed>|null */
    public function getScenario(): ?array
    {
        return $this->scenario;
    }

    public function getFailureReason(): ?string
    {
        return $this->failureReason;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    /** @param array<mixed> $scenario */
    public function propose(array $scenario): bool
    {
        if ($this->status !== TrainingRequestStatus::EXPLORING) {
            return false;
        }

        $this->scenario = $scenario;
        $this->status = TrainingRequestStatus::PROPOSED;

        return true;
    }

    /** A person's decision. */
    public function decide(bool $validated): bool
    {
        if ($this->status !== TrainingRequestStatus::PROPOSED) {
            return false;
        }

        $this->status = $validated ? TrainingRequestStatus::VALIDATED : TrainingRequestStatus::REJECTED;

        return true;
    }

    public function runEnded(AgentRunStatus $status, ?string $reason = null): void
    {
        $this->status = match (true) {
            $this->status === TrainingRequestStatus::RECORDING && $status === AgentRunStatus::SUCCEEDED
                => TrainingRequestStatus::COMPLETED,
            // An exploration still here proposed nothing: nothing to offer.
            in_array($this->status, [TrainingRequestStatus::RECORDING, TrainingRequestStatus::EXPLORING], true)
                => TrainingRequestStatus::FAILED,
            default => $this->status,
        };
        $this->failureReason = $this->status === TrainingRequestStatus::FAILED ? $reason : null;
    }
}
