<?php

declare(strict_types=1);

namespace Learning\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 14, PR 14.1: Versioned publication snapshot of a course (`initial`, `minor`, `major`).
 * Minor updates increment `minor_number` (v1.0 -> v1.1) without triggering recertification;
 * Major updates increment `version_number` (v1.1 -> v2.0) and trigger idempotent `delta_assignment`
 * rows for previously certified learners on the changed lessons only.
 */
#[ORM\Entity]
#[ORM\Table(name: 'course_version')]
#[ORM\Index(name: 'IDX_COURSE_VERSION_WS_COURSE', columns: ['workspace_id', 'course_id', 'published_at'])]
#[ORM\Index(name: 'FK_COURSE_VERSION_USER', columns: ['published_by_id'])]
#[ORM\UniqueConstraint(name: 'UNIQ_COURSE_VERSION_NUM', columns: ['course_id', 'version_number', 'minor_number'])]
class CourseVersionEntity implements WorkspaceScoped
{
    public const KIND_INITIAL = 'initial';
    public const KIND_MINOR = 'minor';
    public const KIND_MAJOR = 'major';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: CourseEntity::class)]
    #[ORM\JoinColumn(name: 'course_id', nullable: false, onDelete: 'CASCADE')]
    private CourseEntity $course;

    #[ORM\Column(name: 'version_number', type: Types::INTEGER)]
    private int $versionNumber;

    #[ORM\Column(name: 'minor_number', type: Types::INTEGER, options: ['default' => 0])]
    private int $minorNumber;

    #[ORM\Column(name: 'kind', type: Types::STRING, length: 12, options: ['default' => 'initial'])]
    private string $kind;

    #[ORM\Column(name: 'changelog', type: Types::TEXT, nullable: true, length: 65535)]
    private ?string $changelog;

    /** @var list<string> */
    #[ORM\Column(name: 'changed_lesson_ids', type: Types::JSON)]
    private array $changedLessonIds;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'published_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $publishedBy;

    #[ORM\Column(name: 'published_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $publishedAt;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    /** @param list<string> $changedLessonIds */
    public function __construct(
        CourseEntity $course,
        int $versionNumber,
        int $minorNumber,
        string $kind,
        ?string $changelog,
        array $changedLessonIds,
        ?UserEntity $publishedBy,
    ) {
        $now = new DateTimeImmutable();
        $this->id = new Id();
        $this->workspace = $course->getWorkspace();
        $this->course = $course;
        $this->versionNumber = max(1, $versionNumber);
        $this->minorNumber = max(0, $minorNumber);
        $this->kind = in_array($kind, [self::KIND_INITIAL, self::KIND_MINOR, self::KIND_MAJOR], true)
            ? $kind
            : self::KIND_MINOR;
        $cleanLog = is_string($changelog) ? trim($changelog) : '';
        $this->changelog = $cleanLog !== '' ? mb_substr($cleanLog, 0, 4000) : null;
        $this->changedLessonIds = array_values(array_unique(array_filter(
            $changedLessonIds,
            static fn(mixed $v): bool => is_string($v) && trim($v) !== '',
        )));
        $this->publishedBy = $publishedBy;
        $this->publishedAt = $now;
        $this->createdAt = $now;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getCourse(): CourseEntity
    {
        return $this->course;
    }

    public function getVersionNumber(): int
    {
        return $this->versionNumber;
    }

    public function getMinorNumber(): int
    {
        return $this->minorNumber;
    }

    public function label(): string
    {
        return "v{$this->versionNumber}.{$this->minorNumber}";
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getChangelog(): ?string
    {
        return $this->changelog;
    }

    /** @return list<string> */
    public function getChangedLessonIds(): array
    {
        return $this->changedLessonIds;
    }

    public function getPublishedBy(): ?UserEntity
    {
        return $this->publishedBy;
    }

    public function getPublishedAt(): DateTimeInterface
    {
        return $this->publishedAt;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}
