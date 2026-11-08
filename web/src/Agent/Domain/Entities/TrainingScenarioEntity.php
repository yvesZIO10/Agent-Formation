<?php

declare(strict_types=1);

namespace Agent\Domain\Entities;

use Agent\Domain\ValueObjects\ScenarioRehearsal;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * One version of the scenario of a request: the agent's first, then each
 * correction from the conversation. Kept, never rewritten, for the canvas.
 */
#[ORM\Entity]
#[ORM\Table(name: 'training_request_scenario')]
#[ORM\UniqueConstraint(columns: ['training_request_id', 'number'])]
class TrainingScenarioEntity implements WorkspaceScoped
{
    public const SOURCE_AGENT = 'agent';
    public const SOURCE_CONVERSATION = 'conversation';
    /** Corrected by hand in the canvas. */
    public const SOURCE_EDITOR = 'editor';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: TrainingRequestEntity::class)]
    #[ORM\JoinColumn(name: 'training_request_id', nullable: false, onDelete: 'CASCADE')]
    private TrainingRequestEntity $trainingRequest;

    #[ORM\Column(type: Types::INTEGER)]
    private int $number;

    /** @var array<mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $scenario;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $source;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'author_id', onDelete: 'SET NULL')]
    private ?UserEntity $author;

    #[ORM\Column(type: Types::STRING, enumType: ScenarioRehearsal::class, length: 16)]
    private ScenarioRehearsal $rehearsal;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    /** @param array<mixed> $scenario */
    public function __construct(
        TrainingRequestEntity $request,
        int $number,
        array $scenario,
        string $source,
        ?UserEntity $author,
        ScenarioRehearsal $rehearsal,
    ) {
        $this->id = new Id();
        $this->workspace = $request->getWorkspace();
        $this->trainingRequest = $request;
        $this->number = $number;
        $this->scenario = $scenario;
        $this->source = $source;
        $this->author = $author;
        $this->rehearsal = $rehearsal;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getNumber(): int
    {
        return $this->number;
    }

    /** @return array<mixed> */
    public function getScenario(): array
    {
        return $this->scenario;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getRehearsal(): ScenarioRehearsal
    {
        return $this->rehearsal;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function rehearsed(bool $succeeded): void
    {
        $this->rehearsal = $succeeded ? ScenarioRehearsal::SUCCEEDED : ScenarioRehearsal::FAILED;
        if ($succeeded) {
            $this->scenario['rejouable'] = true;
        }
    }

    /**
     * The text around the gestures, edited in the canvas: the version keeps
     * its gestures and its rehearsal, only what it says changes.
     *
     * @param array<mixed> $scenario
     */
    public function rewrite(array $scenario): void
    {
        $this->scenario = $scenario;
    }

    public function replay(): void
    {
        $this->rehearsal = ScenarioRehearsal::PENDING;
    }
}
