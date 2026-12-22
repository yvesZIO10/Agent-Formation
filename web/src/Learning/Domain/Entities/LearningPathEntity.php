<?php

declare(strict_types=1);

namespace Learning\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A learning path of a company (lot 6, palier 4): its courses in an order,
 * inside the company only. Ordered, a course opens once the one before is
 * finished; else the order is a suggestion. A draft until it is published.
 */
#[ORM\Entity]
#[ORM\Table(name: 'learning_path')]
#[ORM\Index(columns: ['workspace_id', 'status'])]
class LearningPathEntity implements WorkspaceScoped
{
    public const DRAFT = 'draft';
    public const PUBLISHED = 'published';
    public const ARCHIVED = 'archived';
    public const STATUSES = [self::DRAFT, self::PUBLISHED, self::ARCHIVED];

    public const TITLE_MAX = 120;
    public const DESCRIPTION_MAX = 4000;
    public const COURSES_MAX = 30;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\Column(type: Types::STRING, length: self::TITLE_MAX)]
    private string $title;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    private int $revision = 1;

    /** The order imposed: a course opens once the one before is finished. */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $ordered = false;

    #[ORM\Column(type: Types::STRING, length: 20)]
    private string $status = self::DRAFT;

    #[ORM\Column(name: 'published_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $publishedAt = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'created_by_id', onDelete: 'SET NULL')]
    private ?UserEntity $createdBy;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    public function __construct(WorkspaceEntity $workspace, UserEntity $by, string $title)
    {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->createdBy = $by;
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

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    public function nextRevision(): void
    {
        ++$this->revision;
        $this->touch();
    }

    public function isOrdered(): bool
    {
        return $this->ordered;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getPublishedAt(): ?DateTimeInterface
    {
        return $this->publishedAt;
    }

    public function getCreatedBy(): ?UserEntity
    {
        return $this->createdBy;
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
            throw new InvalidArgumentException('A path has a title of ' . self::TITLE_MAX . ' characters at most.');
        }
        $this->title = $title;
        $this->touch();
    }

    public function describe(?string $description): void
    {
        $description = trim((string) $description);
        if (mb_strlen($description) > self::DESCRIPTION_MAX) {
            throw new InvalidArgumentException('The description of a path has ' . self::DESCRIPTION_MAX . ' characters at most.');
        }
        $this->description = $description === '' ? null : $description;
        $this->touch();
    }

    public function order(bool $ordered): void
    {
        $this->ordered = $ordered;
        $this->touch();
    }

    public function publish(): void
    {
        $this->status = self::PUBLISHED;
        $this->publishedAt = new DateTimeImmutable();
        $this->touch();
    }

    /** Back to a draft, or put away. */
    public function withdraw(bool $archived): void
    {
        $this->status = $archived ? self::ARCHIVED : self::DRAFT;
        $this->touch();
    }

    public function touch(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }
}
