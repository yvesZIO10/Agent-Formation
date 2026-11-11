<?php

declare(strict_types=1);

namespace Learning\Domain\Entities;

use Agent\Domain\Entities\TrainingRequestEntity;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A tutorial of the agent filed in the library of its company (lot 6): one
 * per request, with the words a creator gave it and its software. It is not
 * published by itself: it enters a course as a lesson, and the course is
 * what is published. Archived, it leaves the list a creator picks from.
 */
#[ORM\Entity]
#[ORM\Table(name: 'tutorial')]
class TutorialEntity implements WorkspaceScoped
{
    public const TITLE_MAX = 120;
    public const DESCRIPTION_MAX = 4000;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\OneToOne(targetEntity: TrainingRequestEntity::class)]
    #[ORM\JoinColumn(name: 'training_request_id', nullable: false, onDelete: 'CASCADE')]
    private TrainingRequestEntity $trainingRequest;

    #[ORM\ManyToOne(targetEntity: SoftwareEntity::class)]
    #[ORM\JoinColumn(name: 'software_id', onDelete: 'SET NULL')]
    private ?SoftwareEntity $software;

    #[ORM\Column(type: Types::STRING, length: self::TITLE_MAX)]
    private string $title;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(name: 'archived_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $archivedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    public function __construct(TrainingRequestEntity $request, string $title, ?SoftwareEntity $software)
    {
        $this->id = new Id();
        $this->trainingRequest = $request;
        $this->workspace = $request->getWorkspace();
        $this->software = $software;
        $this->entitle($title);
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

    public function getSoftware(): ?SoftwareEntity
    {
        return $this->software;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function isArchived(): bool
    {
        return $this->archivedAt !== null;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function entitle(string $title): void
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > self::TITLE_MAX) {
            throw new InvalidArgumentException('A tutorial has a title of ' . self::TITLE_MAX . ' characters at most.');
        }
        $this->title = $title;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function describe(?string $description): void
    {
        $description = trim((string) $description);
        if (mb_strlen($description) > self::DESCRIPTION_MAX) {
            throw new InvalidArgumentException('A description has ' . self::DESCRIPTION_MAX . ' characters at most.');
        }
        $this->description = $description === '' ? null : $description;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function file(?SoftwareEntity $software): void
    {
        $this->software = $software;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function archive(bool $archived): void
    {
        if ($archived !== $this->isArchived()) {
            $this->archivedAt = $archived ? new DateTimeImmutable() : null;
            $this->updatedAt = new DateTimeImmutable();
        }
    }
}
