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
 * A course of a company (lot 6): what is built, published, assigned and,
 * later, sold. Its sheet says what it teaches; its programme is its sections
 * and their lessons. A draft until a creator publishes it; archived, it
 * leaves the catalogue and keeps what was learnt on it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'course')]
#[ORM\Index(columns: ['workspace_id', 'status'])]
#[ORM\Index(name: 'FK_COURSE_APPROVED_BY', columns: ['approved_by_id'])]
class CourseEntity implements WorkspaceScoped
{
    public const DRAFT = 'draft';
    public const PUBLISHED = 'published';
    public const ARCHIVED = 'archived';
    public const STATUSES = [self::DRAFT, self::PUBLISHED, self::ARCHIVED];

    public const APPROVAL_NONE = 'none';
    public const APPROVAL_PENDING = 'pending';
    public const APPROVAL_APPROVED = 'approved';
    public const APPROVAL_REJECTED = 'rejected';

    public const LEVELS = ['all', 'beginner', 'intermediate', 'advanced'];

    public const TITLE_MAX = 120;
    public const SUBTITLE_MAX = 200;
    public const DESCRIPTION_MAX = 8000;
    /** What is learnt, what is needed: a few short lines each. */
    public const LINES_MAX = 12;
    public const LINE_MAX = 200;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\Column(type: Types::STRING, length: self::TITLE_MAX)]
    private string $title;

    #[ORM\Column(type: Types::STRING, length: self::SUBTITLE_MAX, nullable: true)]
    private ?string $subtitle = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $objectives = [];

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $requirements = [];

    #[ORM\Column(type: Types::STRING, length: 20)]
    private string $level = 'all';

    #[ORM\Column(type: Types::STRING, length: 10)]
    private string $language;

    /** Progressive unlocking (lot 6, palier 3): a lesson opens once the one before is finished, a quiz passed. */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $progressive = false;

    #[ORM\ManyToOne(targetEntity: SoftwareEntity::class)]
    #[ORM\JoinColumn(name: 'software_id', onDelete: 'SET NULL')]
    private ?SoftwareEntity $software = null;

    #[ORM\ManyToOne(targetEntity: CategoryEntity::class)]
    #[ORM\JoinColumn(name: 'category_id', onDelete: 'SET NULL')]
    private ?CategoryEntity $category = null;

    /** The image of the course in the bucket, as the platform drew it again: null while it has none. */
    #[ORM\Column(name: 'image_key', type: Types::STRING, length: 255, nullable: true)]
    private ?string $imageKey = null;

    #[ORM\Column(type: Types::STRING, length: 20)]
    private string $status = self::DRAFT;

    #[ORM\Column(name: 'published_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $publishedAt = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'published_by_id', onDelete: 'SET NULL')]
    private ?UserEntity $publishedBy = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'created_by_id', onDelete: 'SET NULL')]
    private ?UserEntity $createdBy;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    /** Lot 14, PR 14.1: Major version integer (1, 2, 3...) for Delta Recertification. */
    #[ORM\Column(name: 'current_version', type: Types::INTEGER, options: ['default' => 1])]
    private int $currentVersion = 1;

    /** Lot 14, PR 14.1: Minor revision integer (0, 1, 2...) for non-breaking updates. */
    #[ORM\Column(name: 'current_minor', type: Types::INTEGER, options: ['default' => 0])]
    private int $currentMinor = 0;

    /** Lot 14, PR 14.1: Last explicit version publication timestamp (for C16 freshness badge). */
    #[ORM\Column(name: 'last_versioned_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $lastVersionedAt = null;

    /** Lot 14, PR 14.2: Scheduled compliance review due date. */
    #[ORM\Column(name: 'review_due_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $reviewDueAt = null;

    /** Lot 14, PR 14.2: Optional recurring review cadence in days (e.g. 90, 180, 365). */
    #[ORM\Column(name: 'review_interval_days', type: Types::INTEGER, nullable: true)]
    private ?int $reviewIntervalDays = null;

    /** Lot 14, PR 14.2: Formal Enterprise approval status (`none` | `pending` | `approved` | `rejected`). */
    #[ORM\Column(name: 'approval_status', type: Types::STRING, length: 24, options: ['default' => self::APPROVAL_NONE])]
    private string $approvalStatus = self::APPROVAL_NONE;

    #[ORM\Column(name: 'approved_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $approvedAt = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'approved_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $approvedBy = null;

    public function __construct(WorkspaceEntity $workspace, UserEntity $by, string $title, string $language)
    {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->createdBy = $by;
        $this->language = mb_substr($language, 0, 10);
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

    public function getSubtitle(): ?string
    {
        return $this->subtitle;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    /** @return list<string> */
    public function getObjectives(): array
    {
        return $this->objectives;
    }

    /** @return list<string> */
    public function getRequirements(): array
    {
        return $this->requirements;
    }

    public function getLevel(): string
    {
        return $this->level;
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    public function getSoftware(): ?SoftwareEntity
    {
        return $this->software;
    }

    public function getCategory(): ?CategoryEntity
    {
        return $this->category;
    }

    public function getImageKey(): ?string
    {
        return $this->imageKey;
    }

    public function illustrate(?string $key): void
    {
        $this->imageKey = $key;
        $this->touch();
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getPublishedAt(): ?DateTimeInterface
    {
        return $this->publishedAt;
    }

    public function getPublishedBy(): ?UserEntity
    {
        return $this->publishedBy;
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

    public function getCurrentVersion(): int
    {
        return max(1, $this->currentVersion);
    }

    public function getCurrentMinor(): int
    {
        return max(0, $this->currentMinor);
    }

    public function versionLabel(): string
    {
        return "v{$this->getCurrentVersion()}.{$this->getCurrentMinor()}";
    }

    public function getLastVersionedAt(): ?DateTimeInterface
    {
        return $this->lastVersionedAt;
    }

    public function bumpMinor(): void
    {
        $now = new DateTimeImmutable();
        $this->currentMinor = $this->getCurrentMinor() + 1;
        $this->lastVersionedAt = $now;
        $this->updatedAt = $now;
    }

    public function bumpMajor(): void
    {
        $now = new DateTimeImmutable();
        $this->currentVersion = $this->getCurrentVersion() + 1;
        $this->currentMinor = 0;
        $this->lastVersionedAt = $now;
        $this->updatedAt = $now;
    }

    /**
     * Brief C16: Freshness badge data for the course (available on ALL tiers including Standard).
     * Returns Unix timestamp in seconds (`updated_at`) for `dateOf`/`dateTimeOf`.
     *
     * @return array{version_number:int,minor_number:int,version_label:string,status:string,updated_at:int,days_since_update:int}
     */
    public function freshness(): array
    {
        $ref = $this->lastVersionedAt ?? $this->publishedAt ?? $this->updatedAt;
        $now = new DateTimeImmutable();
        $days = max(0, (int) floor(($now->getTimestamp() - $ref->getTimestamp()) / 86400));
        $status = $days > 180 ? 'stale' : ($days >= 90 ? 'aging' : 'fresh');

        return [
            'version_number' => $this->getCurrentVersion(),
            'minor_number' => $this->getCurrentMinor(),
            'version_label' => $this->versionLabel(),
            'status' => $status,
            'updated_at' => $ref->getTimestamp(),
            'days_since_update' => $days,
        ];
    }

    public function entitle(string $title): void
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > self::TITLE_MAX) {
            throw new InvalidArgumentException('A course has a title of ' . self::TITLE_MAX . ' characters at most.');
        }
        $this->title = $title;
        $this->touch();
    }

    /**
     * What the sheet says besides the title.
     *
     * @param list<string> $objectives
     * @param list<string> $requirements
     */
    public function describe(?string $subtitle, ?string $description, array $objectives, array $requirements, string $level, string $language): void
    {
        $subtitle = trim((string) $subtitle);
        $description = trim((string) $description);
        if (mb_strlen($subtitle) > self::SUBTITLE_MAX || mb_strlen($description) > self::DESCRIPTION_MAX) {
            throw new InvalidArgumentException('The subtitle has ' . self::SUBTITLE_MAX . ' characters at most, the description ' . self::DESCRIPTION_MAX . '.');
        }
        if (!in_array($level, self::LEVELS, true)) {
            throw new InvalidArgumentException('The level is all, beginner, intermediate or advanced.');
        }
        if (preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', $language) !== 1) {
            throw new InvalidArgumentException('The language is a code such as fr or fr-FR.');
        }
        $this->subtitle = $subtitle === '' ? null : $subtitle;
        $this->description = $description === '' ? null : $description;
        $this->objectives = self::lines($objectives);
        $this->requirements = self::lines($requirements);
        $this->level = $level;
        $this->language = $language;
        $this->touch();
    }

    public function file(?SoftwareEntity $software, ?CategoryEntity $category): void
    {
        $this->software = $software;
        $this->category = $category;
        $this->touch();
    }

    public function publish(UserEntity $by): void
    {
        $this->status = self::PUBLISHED;
        $this->publishedAt = new DateTimeImmutable();
        $this->publishedBy = $by;
        $this->touch();
    }

    /** Back to a draft, or put away. */
    public function withdraw(bool $archived): void
    {
        $this->status = $archived ? self::ARCHIVED : self::DRAFT;
        $this->touch();
    }

    /** Its programme changed: the course did. */
    public function isProgressive(): bool
    {
        return $this->progressive;
    }

    public function unlockProgressively(bool $on): void
    {
        $this->progressive = $on;
        $this->touch();
    }

    public function touch(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }

    public function getReviewDueAt(): ?DateTimeInterface
    {
        return $this->reviewDueAt;
    }

    public function getReviewIntervalDays(): ?int
    {
        return $this->reviewIntervalDays;
    }

    public function scheduleReview(?DateTimeInterface $dueAt, ?int $intervalDays): void
    {
        if ($intervalDays !== null && ($intervalDays < 1 || $intervalDays > 3650)) {
            throw new InvalidArgumentException('La périodicité de revue doit être comprise entre 1 et 3650 jours.');
        }
        $this->reviewDueAt = $dueAt;
        $this->reviewIntervalDays = $intervalDays;
        $this->touch();
    }

    public function getApprovalStatus(): string
    {
        return $this->approvalStatus;
    }

    public function getApprovedAt(): ?DateTimeInterface
    {
        return $this->approvedAt;
    }

    public function getApprovedBy(): ?UserEntity
    {
        return $this->approvedBy;
    }

    public function markApprovalPending(): void
    {
        $this->approvalStatus = self::APPROVAL_PENDING;
        $this->touch();
    }

    public function markApproved(UserEntity $by): void
    {
        $this->approvalStatus = self::APPROVAL_APPROVED;
        $this->approvedAt = new DateTimeImmutable();
        $this->approvedBy = $by;
        if ($this->reviewIntervalDays !== null && $this->reviewIntervalDays > 0) {
            $now = new DateTimeImmutable();
            if ($this->reviewDueAt === null || $this->reviewDueAt <= $now) {
                $this->reviewDueAt = $now->modify('+' . $this->reviewIntervalDays . ' days');
            }
        }
        $this->touch();
    }

    public function markRejected(): void
    {
        $this->approvalStatus = self::APPROVAL_REJECTED;
        $this->touch();
    }

    /**
     * Lot 14, PR 14.2: Governance & approval metadata payload (all dates as Unix timestamps in seconds).
     *
     * @return array{
     *     review_due_at:?int,
     *     review_overdue:bool,
     *     review_interval_days:?int,
     *     approval_status:string,
     *     approved_at:?int,
     *     approved_by_name:?string
     * }
     */
    public function governance(): array
    {
        $now = new DateTimeImmutable();
        $approverName = null;
        if ($this->approvedBy !== null) {
            $approverName = trim($this->approvedBy->getFirstName()->value . ' ' . $this->approvedBy->getLastName()->value);
            if ($approverName === '') {
                $approverName = $this->approvedBy->getEmail()->value;
            }
        }

        return [
            'review_due_at' => $this->reviewDueAt?->getTimestamp(),
            'review_overdue' => $this->reviewDueAt !== null && $this->reviewDueAt < $now,
            'review_interval_days' => $this->reviewIntervalDays,
            'approval_status' => $this->approvalStatus,
            'approved_at' => $this->approvedAt?->getTimestamp(),
            'approved_by_name' => $approverName,
        ];
    }

    /**
     * @param array<mixed> $lines
     * @return list<string>
     */
    private static function lines(array $lines): array
    {
        $kept = [];
        foreach ($lines as $line) {
            $line = is_string($line) ? trim($line) : '';
            if ($line === '') {
                continue;
            }
            if (mb_strlen($line) > self::LINE_MAX) {
                throw new InvalidArgumentException('A line has ' . self::LINE_MAX . ' characters at most.');
            }
            $kept[] = $line;
        }
        if (count($kept) > self::LINES_MAX) {
            throw new InvalidArgumentException('A list has ' . self::LINES_MAX . ' lines at most.');
        }

        return $kept;
    }
}
