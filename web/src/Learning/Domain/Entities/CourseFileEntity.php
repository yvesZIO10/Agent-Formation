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
 * A file a creator sent for a course (lot 6): the audio or the document of a
 * lesson, or a resource joined to one. Sent by the browser piece by piece to
 * the private bucket, under the prefix of its company; its bytes count in the
 * storage of the company from the first piece, and are given back when it goes.
 */
#[ORM\Entity]
#[ORM\Table(name: 'course_file')]
#[ORM\Index(columns: ['workspace_id', 'status'])]
class CourseFileEntity implements WorkspaceScoped
{
    public const AUDIO = 'audio';
    public const DOCUMENT = 'document';
    public const ATTACHMENT = 'attachment';
    public const KINDS = [self::AUDIO, self::DOCUMENT, self::ATTACHMENT];

    public const UPLOADING = 'uploading';
    public const READY = 'ready';

    public const NAME_MAX = 200;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\Column(type: Types::STRING, length: 20)]
    private string $kind;

    /** The name the creator's file had, shown and given back at a download: never a path in the bucket. */
    #[ORM\Column(type: Types::STRING, length: self::NAME_MAX)]
    private string $name;

    /** What the bytes are, read from them once they are all there. */
    #[ORM\Column(type: Types::STRING, length: 120, nullable: true)]
    private ?string $mime = null;

    #[ORM\Column(type: Types::BIGINT)]
    private int $size;

    #[ORM\Column(name: 'duration_ms', type: Types::INTEGER, nullable: true)]
    private ?int $durationMs = null;

    #[ORM\Column(type: Types::STRING, length: 20)]
    private string $status = self::UPLOADING;

    #[ORM\Column(name: 'upload_id', type: Types::STRING, length: 255, nullable: true)]
    private ?string $uploadId = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'created_by_id', onDelete: 'SET NULL')]
    private ?UserEntity $createdBy;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    public function __construct(WorkspaceEntity $workspace, UserEntity $by, string $kind, string $name, int $size)
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('A file is an audio, a document or an attachment.');
        }
        // Only the last part of what was sent: a name, never a path.
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', basename(str_replace('\\', '/', $name))));
        if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
            throw new InvalidArgumentException('A file has a name of ' . self::NAME_MAX . ' characters at most.');
        }
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->createdBy = $by;
        $this->kind = $kind;
        $this->name = $name;
        $this->size = $size;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getMime(): ?string
    {
        return $this->mime;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isReady(): bool
    {
        return $this->status === self::READY;
    }

    public function getUploadId(): ?string
    {
        return $this->uploadId;
    }

    public function getCreatedBy(): ?UserEntity
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    /** Everything of this file in the bucket. */
    public function prefix(): string
    {
        return "media/{$this->workspace->getId()}/course-files/{$this->id}/";
    }

    /** One object, under a name of ours: the name of the creator never reaches the bucket. */
    public function key(): string
    {
        return $this->prefix() . 'file';
    }

    public function getDurationMs(): ?int
    {
        return $this->durationMs;
    }

    public function lasts(int $durationMs): void
    {
        $this->durationMs = $durationMs;
    }

    public function open(string $uploadId): void
    {
        $this->uploadId = $uploadId;
    }

    public function received(string $mime): void
    {
        $this->mime = mb_substr($mime, 0, 120);
        $this->status = self::READY;
        $this->uploadId = null;
    }
}
