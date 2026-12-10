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
 * Lot 14, PR 14.2: Immutable formal approval record for a course version (Enterprise governance).
 * Once decided (`approved` or `rejected`), a record is never mutated; new submissions create new rows.
 */
#[ORM\Entity]
#[ORM\Table(name: 'course_approval')]
#[ORM\Index(name: 'IDX_COURSE_APPROVAL_COURSE', columns: ['workspace_id', 'course_id', 'requested_at'])]
#[ORM\Index(name: 'IDX_COURSE_APPROVAL_STATUS', columns: ['workspace_id', 'status'])]
#[ORM\Index(name: 'FK_COURSE_APPROVAL_COURSE', columns: ['course_id'])]
#[ORM\Index(name: 'FK_COURSE_APPROVAL_REQ_BY', columns: ['requested_by_id'])]
#[ORM\Index(name: 'FK_COURSE_APPROVAL_DEC_BY', columns: ['decided_by_id'])]
class CourseApprovalEntity implements WorkspaceScoped
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_CANCELLED = 'cancelled';

    public const NOTE_MAX = 2000;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: CourseEntity::class)]
    #[ORM\JoinColumn(name: 'course_id', nullable: false, onDelete: 'CASCADE')]
    private CourseEntity $course;

    #[ORM\Column(name: 'version_number', type: Types::INTEGER, options: ['default' => 1])]
    private int $versionNumber;

    #[ORM\Column(type: Types::STRING, length: 24, options: ['default' => self::STATUS_PENDING])]
    private string $status = self::STATUS_PENDING;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'requested_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $requestedBy;

    #[ORM\Column(name: 'requested_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $requestedAt;

    #[ORM\Column(name: 'request_note', type: Types::TEXT, nullable: true, length: 65535)]
    private ?string $requestNote = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'decided_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $decidedBy = null;

    #[ORM\Column(name: 'decided_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $decidedAt = null;

    #[ORM\Column(name: 'decision_note', type: Types::TEXT, nullable: true, length: 65535)]
    private ?string $decisionNote = null;

    public function __construct(
        WorkspaceEntity $workspace,
        CourseEntity $course,
        UserEntity $requestedBy,
        ?string $requestNote = null,
    ) {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->course = $course;
        $this->versionNumber = $course->getCurrentVersion();
        $this->requestedBy = $requestedBy;
        $this->requestedAt = new DateTimeImmutable();
        $clean = trim((string) $requestNote);
        $this->requestNote = $clean === '' ? null : mb_substr($clean, 0, self::NOTE_MAX);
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

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function getRequestedBy(): ?UserEntity
    {
        return $this->requestedBy;
    }

    public function getRequestedAt(): DateTimeInterface
    {
        return $this->requestedAt;
    }

    public function getRequestNote(): ?string
    {
        return $this->requestNote;
    }

    public function getDecidedBy(): ?UserEntity
    {
        return $this->decidedBy;
    }

    public function getDecidedAt(): ?DateTimeInterface
    {
        return $this->decidedAt;
    }

    public function getDecisionNote(): ?string
    {
        return $this->decisionNote;
    }

    public function approve(UserEntity $decider, ?string $note = null): void
    {
        if (!$this->isPending()) {
            throw new InvalidArgumentException('Cette demande d’approbation a déjà été traitée.');
        }
        $clean = trim((string) $note);
        $this->status = self::STATUS_APPROVED;
        $this->decidedBy = $decider;
        $this->decidedAt = new DateTimeImmutable();
        $this->decisionNote = $clean === '' ? null : mb_substr($clean, 0, self::NOTE_MAX);
    }

    public function reject(UserEntity $decider, string $reason): void
    {
        if (!$this->isPending()) {
            throw new InvalidArgumentException('Cette demande d’approbation a déjà été traitée.');
        }
        $clean = trim($reason);
        if ($clean === '') {
            throw new InvalidArgumentException('Un motif est obligatoire pour rejeter une approbation.');
        }
        $this->status = self::STATUS_REJECTED;
        $this->decidedBy = $decider;
        $this->decidedAt = new DateTimeImmutable();
        $this->decisionNote = mb_substr($clean, 0, self::NOTE_MAX);
    }
}
