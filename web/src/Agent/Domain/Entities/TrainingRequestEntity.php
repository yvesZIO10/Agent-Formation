<?php

declare(strict_types=1);

namespace Agent\Domain\Entities;

use Agent\Domain\ValueObjects\AgentRunStatus;
use Agent\Domain\ValueObjects\ScenarioRehearsal;
use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Agent\Domain\ValueObjects\TrainingSoftware;
use DateTimeImmutable;
use DateTimeInterface;
use Conversation\Domain\Entities\ConversationAttachmentEntity;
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

    /**
     * A file joined to the thread, that the agent picks when a page asks for a file (décision du 11/11): never a
     * file of the workstation taken at random.
     */
    #[ORM\ManyToOne(targetEntity: ConversationAttachmentEntity::class)]
    #[ORM\JoinColumn(name: 'sample_attachment_id', onDelete: 'SET NULL')]
    private ?ConversationAttachmentEntity $sample = null;

    #[ORM\Column(type: Types::TEXT)]
    private string $prompt;

    /** A title of a few words by Claude, for a request asked without a conversation (lot 5, D). */
    #[ORM\Column(type: Types::STRING, length: 80, nullable: true)]
    private ?string $title = null;

    #[ORM\Column(type: Types::STRING, enumType: TrainingSoftware::class, length: 16)]
    private TrainingSoftware $software;

    /** The page the browser opens, for `TrainingSoftware::WEB` only. */
    #[ORM\Column(type: Types::STRING, length: 2048, nullable: true)]
    private ?string $url;

    /** For `TrainingSoftware::APPLICATION` only: its name as the creator says it, or its location on the workstation. */
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $application = null;

    #[ORM\Column(type: Types::STRING, enumType: TrainingRequestStatus::class, length: 16)]
    private TrainingRequestStatus $status = TrainingRequestStatus::SUBMITTED;

    /** @var array<mixed>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $scenario = null;

    /** The version `scenario` holds, the one the agent plays. Null for a request older than versions. */
    #[ORM\ManyToOne(targetEntity: TrainingScenarioEntity::class, cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'current_scenario_id', onDelete: 'SET NULL')]
    private ?TrainingScenarioEntity $currentScenario = null;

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
        ?string $application = null,
    ) {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->requestedBy = $requestedBy;
        $this->prompt = $prompt;
        $this->software = $software;
        $this->url = $software === TrainingSoftware::WEB ? $url : null;
        $this->application = $software === TrainingSoftware::APPLICATION ? $application : null;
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

    public function getApplication(): ?string
    {
        return $this->application;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function entitle(?string $title): void
    {
        $this->title = $title === null ? null : mb_substr($title, 0, 80);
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

    public function getCurrentScenario(): ?TrainingScenarioEntity
    {
        return $this->currentScenario;
    }

    public function getRequestedBy(): ?UserEntity
    {
        return $this->requestedBy;
    }

    public function getSample(): ?ConversationAttachmentEntity
    {
        return $this->sample;
    }

    public function useSample(ConversationAttachmentEntity $sample): void
    {
        $this->sample = $sample;
    }

    /** Whether the current scenario was played through once: only then can it be validated or filmed. */
    public function isRehearsed(): bool
    {
        if ($this->currentScenario !== null) {
            return $this->currentScenario->getRehearsal() === ScenarioRehearsal::SUCCEEDED;
        }

        // Older than versions: the agent proposed it only after a rehearsal.
        return $this->scenario !== null && ($this->scenario['rejouable'] ?? true) !== false;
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

        // The agent proposes only a scenario it rehearsed during the exploration.
        $this->version($scenario, TrainingScenarioEntity::SOURCE_AGENT, null, ScenarioRehearsal::SUCCEEDED);
        $this->status = TrainingRequestStatus::PROPOSED;

        return true;
    }

    /**
     * A correction from the conversation: a new version, never filmed before
     * it is rehearsed. It undoes a validation.
     *
     * @param array<mixed> $scenario
     */
    public function correct(array $scenario, UserEntity $author, string $source = TrainingScenarioEntity::SOURCE_CONVERSATION): ?TrainingScenarioEntity
    {
        if (!$this->status->isCorrectable()) {
            return null;
        }

        $scenario['rejouable'] = false;
        $this->version($scenario, $source, $author, ScenarioRehearsal::PENDING);
        $this->status = TrainingRequestStatus::REHEARSAL_QUEUED;
        $this->failureReason = null;

        return $this->currentScenario;
    }

    /**
     * The words of the current version, its gestures untouched: no new
     * version, no rehearsal. The agent reads only the gestures.
     *
     * @param array<mixed> $scenario
     */
    public function rewriteText(array $scenario): void
    {
        $this->scenario = $scenario;
        $this->currentScenario?->rewrite($scenario);
    }

    /** The current version played again, as it is. */
    public function rehearse(): bool
    {
        if (!$this->status->isCorrectable() || $this->scenario === null) {
            return false;
        }

        $this->currentScenario?->replay();
        $this->status = TrainingRequestStatus::REHEARSAL_QUEUED;
        $this->failureReason = null;

        return true;
    }

    /** A person's decision. Only a rehearsed scenario is validated. */
    public function decide(bool $validated): bool
    {
        if ($this->status !== TrainingRequestStatus::PROPOSED || ($validated && !$this->isRehearsed())) {
            return false;
        }

        $this->status = $validated ? TrainingRequestStatus::VALIDATED : TrainingRequestStatus::REJECTED;

        return true;
    }

    /** The second click: the validated scenario goes to a workstation to be filmed. */
    public function record(): bool
    {
        if ($this->status !== TrainingRequestStatus::VALIDATED || !$this->isRehearsed()) {
            return false;
        }

        $this->status = TrainingRequestStatus::RECORDING_QUEUED;

        return true;
    }

    /** A retouch of the filmed video, on the workstation that filmed it (23/11). */
    public function retouch(): bool
    {
        if ($this->status !== TrainingRequestStatus::COMPLETED) {
            return false;
        }
        $this->status = TrainingRequestStatus::RETOUCH_QUEUED;

        return true;
    }

    /** Queue a dry chapter check on the workstation after a software update (Lot 8). */
    public function queueReplayCheck(): bool
    {
        if ($this->status !== TrainingRequestStatus::COMPLETED) {
            return false;
        }
        $this->status = TrainingRequestStatus::CHECK_QUEUED;

        return true;
    }

    /** Queue selective re-recording of only the changed chapters (Lot 8). */
    public function queueReplayChapters(): bool
    {
        if ($this->status !== TrainingRequestStatus::COMPLETED) {
            return false;
        }
        $this->status = TrainingRequestStatus::REPLAY_QUEUED;

        return true;
    }

    /** Release a queued check/replay back to completed if cancelled before pickup (Lot 8). */
    public function cancelReplayQueue(): void
    {
        if (in_array($this->status, [TrainingRequestStatus::CHECK_QUEUED, TrainingRequestStatus::REPLAY_QUEUED], true)) {
            $this->status = TrainingRequestStatus::COMPLETED;
        }
    }

    /** Server-side 2D lessons (PR 3) never go to a workstation queue. */
    public function markServerRendered(): void
    {
        $this->status = TrainingRequestStatus::COMPLETED;
    }

    /** @param array<mixed> $scenario */
    private function version(array $scenario, string $source, ?UserEntity $author, ScenarioRehearsal $rehearsal): void
    {
        $number = $this->currentScenario?->getNumber() ?? ($this->scenario === null ? 0 : 1);
        $this->currentScenario = new TrainingScenarioEntity($this, $number + 1, $scenario, $source, $author, $rehearsal);
        $this->scenario = $scenario;
    }

    public function runEnded(AgentRunStatus $status, ?string $reason = null): void
    {
        // Postponed on the workstation (10/11): nothing was done, the request waits for a run again.
        if ($status === AgentRunStatus::POSTPONED) {
            $this->status = match ($this->status) {
                TrainingRequestStatus::EXPLORING => TrainingRequestStatus::SUBMITTED,
                TrainingRequestStatus::REHEARSING => TrainingRequestStatus::REHEARSAL_QUEUED,
                TrainingRequestStatus::RECORDING => TrainingRequestStatus::RECORDING_QUEUED,
                TrainingRequestStatus::RETOUCHING => TrainingRequestStatus::RETOUCH_QUEUED,
                TrainingRequestStatus::CHECKING => TrainingRequestStatus::CHECK_QUEUED,
                TrainingRequestStatus::REPLAYING => TrainingRequestStatus::REPLAY_QUEUED,
                default => $this->status,
            };

            return;
        }
        // A retouch, check or selective chapter replay leaves the request filmed: published videos stay untouched until validated.
        if (in_array($this->status, [TrainingRequestStatus::RETOUCHING, TrainingRequestStatus::CHECKING, TrainingRequestStatus::REPLAYING], true)) {
            $this->status = TrainingRequestStatus::COMPLETED;

            return;
        }
        // A rehearsal hands the scenario back to the person, rehearsed or not: they correct it again.
        if ($this->status === TrainingRequestStatus::REHEARSING) {
            $succeeded = $status === AgentRunStatus::SUCCEEDED;
            $this->currentScenario?->rehearsed($succeeded);
            if ($succeeded && $this->scenario !== null) {
                $this->scenario['rejouable'] = true;
            }
            $this->status = TrainingRequestStatus::PROPOSED;
            $this->failureReason = $succeeded ? null : $reason;

            return;
        }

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
