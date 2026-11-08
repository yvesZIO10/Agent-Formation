<?php

declare(strict_types=1);

namespace Agent\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use File\Domain\Entities\FileEntity;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The reduced screen that follows one rehearsed step, for the canvas: an
 * "aperçu" of the brief, never the raw capture. Encrypted in private storage,
 * and erased once the scenario is validated and filmed (ScenarioPreviews).
 * An exploration sends its previews before its scenario exists: the version
 * is set when the scenario is proposed.
 */
#[ORM\Entity]
#[ORM\Table(name: 'scenario_preview')]
#[ORM\UniqueConstraint(columns: ['agent_run_id', 'step'])]
#[ORM\Index(columns: ['created_at'])]
class ScenarioPreviewEntity implements WorkspaceScoped
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: AgentRunEntity::class)]
    #[ORM\JoinColumn(name: 'agent_run_id', nullable: false, onDelete: 'CASCADE')]
    private AgentRunEntity $run;

    #[ORM\ManyToOne(targetEntity: TrainingScenarioEntity::class)]
    #[ORM\JoinColumn(name: 'training_request_scenario_id', onDelete: 'CASCADE')]
    private ?TrainingScenarioEntity $scenario;

    #[ORM\Column(type: Types::INTEGER)]
    private int $step;

    #[ORM\OneToOne(targetEntity: FileEntity::class)]
    #[ORM\JoinColumn(name: 'file_id', nullable: false, onDelete: 'CASCADE')]
    private FileEntity $file;

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $sha256;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    public function __construct(AgentRunEntity $run, ?TrainingScenarioEntity $scenario, int $step, FileEntity $file, string $sha256)
    {
        $this->id = new Id();
        $this->workspace = $run->getTrainingRequest()->getWorkspace();
        $this->run = $run;
        $this->scenario = $scenario;
        $this->step = $step;
        $this->file = $file;
        $this->sha256 = $sha256;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getRun(): AgentRunEntity
    {
        return $this->run;
    }

    public function getScenario(): ?TrainingScenarioEntity
    {
        return $this->scenario;
    }

    public function getStep(): int
    {
        return $this->step;
    }

    public function getFile(): FileEntity
    {
        return $this->file;
    }

    public function getSha256(): string
    {
        return $this->sha256;
    }

    public function attachTo(TrainingScenarioEntity $scenario): void
    {
        $this->scenario = $scenario;
    }
}
