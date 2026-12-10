<?php

declare(strict_types=1);

namespace Learning\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 17, PR 17.1: AI Oral Roleplay scenario & weighted evaluation rubric attached 1-to-1
 * to a `LessonEntity::ROLEPLAY` lesson. Strictly workspace-scoped.
 */
#[ORM\Entity]
#[ORM\Table(name: 'roleplay_scenario')]
#[ORM\Index(name: 'idx_roleplay_scenario_workspace', columns: ['workspace_id'])]
#[ORM\UniqueConstraint(name: 'uniq_roleplay_scenario_lesson', columns: ['lesson_id'])]
class RoleplayScenarioEntity implements WorkspaceScoped
{
    public const MODE_FORMATIVE = 'formative';
    public const MODE_CERTIFYING = 'certifying';
    public const MODES = [self::MODE_FORMATIVE, self::MODE_CERTIFYING];

    public const TONE_BENEVOLENT = 'benevolent';
    public const TONE_REALISTIC = 'realistic';
    public const TONE_DEMANDING = 'demanding';
    public const TONES = [self::TONE_BENEVOLENT, self::TONE_REALISTIC, self::TONE_DEMANDING];

    public const MAX_MINUTES_CAP = 5;
    public const MAX_ATTEMPTS_CAP = 3;
    public const MAX_CRITERIA = 12;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\OneToOne(targetEntity: LessonEntity::class)]
    #[ORM\JoinColumn(name: 'lesson_id', nullable: false, unique: true, onDelete: 'CASCADE')]
    private LessonEntity $lesson;

    #[ORM\Column(name: 'source_sop_id', type: Types::BINARY, length: 16, nullable: true, options: ['fixed' => true])]
    private ?string $sourceSopIdBytes = null;

    #[ORM\Column(name: 'persona_name', type: Types::STRING, length: 120)]
    private string $personaName;

    #[ORM\Column(name: 'persona_role', type: Types::STRING, length: 160)]
    private string $personaRole;

    #[ORM\Column(name: 'persona_tone', type: Types::STRING, length: 40, options: ['default' => 'realistic'])]
    private string $personaTone = self::TONE_REALISTIC;

    #[ORM\Column(name: 'scenario_context', type: Types::TEXT, length: 65535)]
    private string $scenarioContext;

    #[ORM\Column(name: 'learner_objective', type: Types::TEXT, length: 65535)]
    private string $learnerObjective;

    #[ORM\Column(name: 'mode', type: Types::STRING, length: 20, options: ['default' => 'formative'])]
    private string $mode = self::MODE_FORMATIVE;

    #[ORM\Column(name: 'pass_percent', type: Types::SMALLINT, options: ['default' => 80])]
    private int $passPercent = 80;

    #[ORM\Column(name: 'max_minutes', type: Types::SMALLINT, options: ['default' => 5])]
    private int $maxMinutes = self::MAX_MINUTES_CAP;

    #[ORM\Column(name: 'max_attempts', type: Types::SMALLINT, options: ['default' => 3])]
    private int $maxAttempts = self::MAX_ATTEMPTS_CAP;

    #[ORM\Column(name: 'custom_compliance', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $customCompliance = false;

    /** @var list<array{id:string,label:string,description:string,weight:int,mandatory:bool}> */
    #[ORM\Column(name: 'rubric', type: Types::JSON)]
    private array $rubric = [];

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    /**
     * @param list<array{id:string,label:string,description:string,weight:int,mandatory:bool}> $rubric
     */
    public function __construct(
        LessonEntity $lesson,
        string $personaName,
        string $personaRole,
        string $scenarioContext,
        string $learnerObjective,
        array $rubric,
    ) {
        $this->id = new Id();
        $this->workspace = $lesson->getWorkspace();
        $this->lesson = $lesson;
        $this->createdAt = $this->updatedAt = new DateTimeImmutable();
        $this->update(
            $personaName,
            $personaRole,
            self::TONE_REALISTIC,
            $scenarioContext,
            $learnerObjective,
            self::MODE_FORMATIVE,
            80,
            self::MAX_MINUTES_CAP,
            self::MAX_ATTEMPTS_CAP,
            false,
            $rubric,
            null,
        );
    }

    /**
     * @param list<array{id:string,label:string,description:string,weight:int,mandatory:bool}> $rubric
     */
    public function update(
        string $personaName,
        string $personaRole,
        string $personaTone,
        string $scenarioContext,
        string $learnerObjective,
        string $mode,
        int $passPercent,
        int $maxMinutes,
        int $maxAttempts,
        bool $customCompliance,
        array $rubric,
        ?string $sourceSopId = null,
    ): void {
        $name = trim($personaName);
        if ($name === '' || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Le nom du personnage est requis (120 caractères max).');
        }
        $role = trim($personaRole);
        if ($role === '' || mb_strlen($role) > 160) {
            throw new InvalidArgumentException('Le rôle du personnage est requis (160 caractères max).');
        }
        $ctx = trim($scenarioContext);
        if ($ctx === '') {
            throw new InvalidArgumentException('Le contexte de la mise en situation est requis.');
        }
        $obj = trim($learnerObjective);
        if ($obj === '') {
            throw new InvalidArgumentException('L’objectif de l’apprenant est requis.');
        }
        if (!in_array($personaTone, self::TONES, true)) {
            $personaTone = self::TONE_REALISTIC;
        }
        if (!in_array($mode, self::MODES, true)) {
            $mode = self::MODE_FORMATIVE;
        }
        if ($rubric === [] || count($rubric) > self::MAX_CRITERIA) {
            throw new InvalidArgumentException(sprintf(
                'La grille d’évaluation doit contenir entre 1 et %d critères.',
                self::MAX_CRITERIA,
            ));
        }

        $this->personaName = $name;
        $this->personaRole = $role;
        $this->personaTone = $personaTone;
        $this->scenarioContext = mb_substr($ctx, 0, 8000);
        $this->learnerObjective = mb_substr($obj, 0, 4000);
        $this->mode = $mode;
        $this->passPercent = max(1, min(100, $passPercent));
        $this->maxMinutes = max(1, min(self::MAX_MINUTES_CAP, $maxMinutes));
        $this->maxAttempts = max(1, min(self::MAX_ATTEMPTS_CAP, $maxAttempts));
        $this->customCompliance = $customCompliance;
        $this->rubric = array_values($rubric);
        if ($sourceSopId !== null && Uuid::isValid($sourceSopId)) {
            $this->sourceSopIdBytes = Uuid::fromString($sourceSopId)->getBytes();
        } elseif ($sourceSopId === '') {
            $this->sourceSopIdBytes = null;
        }
        $this->updatedAt = new DateTimeImmutable();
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

    public function getSourceSopId(): ?string
    {
        if ($this->sourceSopIdBytes === null) {
            return null;
        }
        $bytes = is_resource($this->sourceSopIdBytes)
            ? stream_get_contents($this->sourceSopIdBytes)
            : $this->sourceSopIdBytes;

        return is_string($bytes) && strlen($bytes) === 16 ? Uuid::fromBytes($bytes)->toString() : null;
    }

    public function getPersonaName(): string
    {
        return $this->personaName;
    }

    public function getPersonaRole(): string
    {
        return $this->personaRole;
    }

    public function getPersonaTone(): string
    {
        return $this->personaTone;
    }

    public function getScenarioContext(): string
    {
        return $this->scenarioContext;
    }

    public function getLearnerObjective(): string
    {
        return $this->learnerObjective;
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function getPassPercent(): int
    {
        return $this->passPercent;
    }

    public function getMaxMinutes(): int
    {
        return $this->maxMinutes;
    }

    public function getMaxAttempts(): int
    {
        return $this->maxAttempts;
    }

    public function isCustomCompliance(): bool
    {
        return $this->customCompliance;
    }

    /**
     * @return list<array{id:string,label:string,description:string,weight:int,mandatory:bool}>
     */
    public function getRubric(): array
    {
        return $this->rubric;
    }

    public function totalWeight(): int
    {
        $sum = 0;
        foreach ($this->rubric as $item) {
            $sum += max(0, $item['weight']);
        }

        return $sum;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => (string) $this->id->getValue(),
            'lesson_id' => (string) $this->lesson->getId()->getValue(),
            'source_sop_id' => $this->getSourceSopId(),
            'persona_name' => $this->personaName,
            'persona_role' => $this->personaRole,
            'persona_tone' => $this->personaTone,
            'scenario_context' => $this->scenarioContext,
            'learner_objective' => $this->learnerObjective,
            'mode' => $this->mode,
            'pass_percent' => $this->passPercent,
            'max_minutes' => $this->maxMinutes,
            'max_attempts' => $this->maxAttempts,
            'custom_compliance' => $this->customCompliance,
            'rubric' => $this->rubric,
            'total_weight' => $this->totalWeight(),
            'criteria_count' => count($this->rubric),
            'updated_at' => $this->updatedAt->getTimestamp(),
        ];
    }
}
