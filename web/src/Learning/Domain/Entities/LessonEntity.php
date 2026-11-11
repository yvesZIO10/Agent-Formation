<?php

declare(strict_types=1);

namespace Learning\Domain\Entities;

use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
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
 * A tutorial in the library of its company (lot 6): one per request. A
 * draft until a creator publishes it; only a published lesson is in the
 * catalogue, and only its video is readable by a learner. It points at the
 * video that was published: a tutorial filmed again stays on the former
 * video until it is published again, a new montage of the same video follows.
 */
#[ORM\Entity]
#[ORM\Table(name: 'lesson')]
#[ORM\Index(columns: ['workspace_id', 'status'])]
class LessonEntity implements WorkspaceScoped
{
    public const DRAFT = 'draft';
    public const PUBLISHED = 'published';
    public const ARCHIVED = 'archived';
    public const STATUSES = [self::DRAFT, self::PUBLISHED, self::ARCHIVED];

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

    #[ORM\ManyToOne(targetEntity: MediaAssetEntity::class)]
    #[ORM\JoinColumn(name: 'media_asset_id', nullable: false, onDelete: 'CASCADE')]
    private MediaAssetEntity $video;

    #[ORM\ManyToOne(targetEntity: SoftwareEntity::class)]
    #[ORM\JoinColumn(name: 'software_id', onDelete: 'SET NULL')]
    private ?SoftwareEntity $software;

    #[ORM\ManyToOne(targetEntity: CategoryEntity::class)]
    #[ORM\JoinColumn(name: 'category_id', onDelete: 'SET NULL')]
    private ?CategoryEntity $category = null;

    #[ORM\Column(type: Types::STRING, length: self::TITLE_MAX)]
    private string $title;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(type: Types::STRING, length: 20)]
    private string $status = self::DRAFT;

    #[ORM\Column(name: 'published_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $publishedAt = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'published_by_id', onDelete: 'SET NULL')]
    private ?UserEntity $publishedBy = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    public function __construct(MediaAssetEntity $video, string $title, ?SoftwareEntity $software)
    {
        $this->id = new Id();
        $this->trainingRequest = $video->getTrainingRequest();
        $this->workspace = $this->trainingRequest->getWorkspace();
        $this->video = $video;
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

    public function getVideo(): MediaAssetEntity
    {
        return $this->video;
    }

    public function getSoftware(): ?SoftwareEntity
    {
        return $this->software;
    }

    public function getCategory(): ?CategoryEntity
    {
        return $this->category;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isPublished(): bool
    {
        return $this->status === self::PUBLISHED;
    }

    public function getPublishedAt(): ?DateTimeInterface
    {
        return $this->publishedAt;
    }

    public function getPublishedBy(): ?UserEntity
    {
        return $this->publishedBy;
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
            throw new InvalidArgumentException('A lesson has a title of ' . self::TITLE_MAX . ' characters at most.');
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

    public function file(?SoftwareEntity $software, ?CategoryEntity $category): void
    {
        $this->software = $software;
        $this->category = $category;
        $this->updatedAt = new DateTimeImmutable();
    }

    /** Published, with the video given: publishing again is how a tutorial filmed again replaces the former one. */
    public function publish(MediaAssetEntity $video, UserEntity $by): void
    {
        $this->video = $video;
        $this->status = self::PUBLISHED;
        $this->publishedAt = $this->updatedAt = new DateTimeImmutable();
        $this->publishedBy = $by;
    }

    /** Back to a draft, or put away: out of the catalogue, its video closed to the learners. */
    public function withdraw(bool $archived): void
    {
        $this->status = $archived ? self::ARCHIVED : self::DRAFT;
        $this->updatedAt = new DateTimeImmutable();
    }
}
