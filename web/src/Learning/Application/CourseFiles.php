<?php

declare(strict_types=1);

namespace Learning\Application;

use Agent\Infrastructure\MediaStore;
use Billing\Application\Services\QuotaService;
use Billing\Domain\ValueObjects\Quota;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use finfo;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseFileEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\LessonResourceEntity;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The files a creator sends for a course (lot 6, palier 1): an audio, a PDF,
 * a resource to take away. The browser sends a file piece by piece to the
 * platform, which writes each piece to the private bucket: no address of the
 * storage is opened to a browser. The storage of the company is counted
 * before the first piece, and given back when the file goes. What the bytes
 * are is read from them, never believed from the name.
 */
class CourseFiles
{
    /** A piece: small enough for one request, large enough for the storage (5 MB at least but the last). */
    public const PART_BYTES = 8 * 1024 * 1024;
    /** Grace period before an uploaded-then-abandoned file is removed from the bucket. */
    public const ORPHAN_HOURS = 24;
    private const PURGE_BATCH = 50;

    private const MB = 1024 * 1024;
    private const MAX_BYTES = [
        CourseFileEntity::VIDEO => 2048 * self::MB,
        CourseFileEntity::AUDIO => 200 * self::MB,
        CourseFileEntity::DOCUMENT => 100 * self::MB,
        CourseFileEntity::ATTACHMENT => 100 * self::MB,
    ];

    /** What the bytes may be, by kind; an attachment is anything but a programme. */
    private const TYPES = [
        CourseFileEntity::VIDEO => ['video/mp4', 'video/quicktime', 'video/webm', 'video/x-matroska', 'video/x-m4v', 'video/3gpp'],
        CourseFileEntity::AUDIO => ['audio/mpeg', 'audio/mp4', 'audio/x-m4a', 'video/mp4', 'audio/wav', 'audio/x-wav', 'audio/ogg', 'audio/aac', 'audio/x-hx-aac-adts'],
        CourseFileEntity::DOCUMENT => ['application/pdf'],
    ];
    private const EXTENSIONS = [
        CourseFileEntity::VIDEO => ['mp4', 'mov', 'webm', 'mkv', 'm4v'],
        CourseFileEntity::AUDIO => ['mp3', 'm4a', 'wav', 'ogg', 'aac'],
        CourseFileEntity::DOCUMENT => ['pdf'],
    ];
    /** Never taken as a resource: a file that runs on the workstation of who opens it. */
    private const PROGRAMMES = ['exe', 'msi', 'bat', 'cmd', 'com', 'scr', 'pif', 'ps1', 'vbs', 'vbe', 'js', 'jse', 'wsf', 'wsh', 'hta', 'jar', 'lnk', 'reg', 'dll', 'sh', 'app', 'apk', 'dmg'];
    private const PROGRAMME_TYPES = ['application/x-dosexec', 'application/x-msdownload', 'application/x-executable', 'application/x-sharedlib', 'application/x-mach-binary', 'text/x-shellscript', 'application/x-msi'];

    public function __construct(
        private EntityManagerInterface $em,
        private MediaStore $store,
        private QuotaService $quotas,
    ) {
    }

    /**
     * A file announced: its place is counted and its upload opened.
     *
     * @return array<string,mixed>
     * @throws CourseFileRefused When the storage of the company is full.
     */
    public function start(WorkspaceEntity $workspace, UserEntity $by, string $kind, string $name, mixed $size, mixed $durationMs = null): array
    {
        $max = self::MAX_BYTES[$kind] ?? throw new InvalidArgumentException('A file is a video, an audio, a document or an attachment.');
        if (!is_int($size) || $size < 1 || $size > $max) {
            throw new InvalidArgumentException('This file is empty or too large: ' . intdiv($max, self::MB) . ' MB at most.');
        }
        $file = new CourseFileEntity($workspace, $by, $kind, $name, $size);
        // How long an audio lasts, as the browser read it: shown, never relied on.
        if ($kind === CourseFileEntity::AUDIO && is_int($durationMs) && $durationMs > 0 && $durationMs <= 24 * 3600 * 1000) {
            $file->lasts($durationMs);
        }
        $this->checkName($file);
        if (!$this->quotas->consume($workspace, Quota::STORAGE_BYTES, $size)) {
            throw new CourseFileRefused('The storage of the company is full.');
        }
        try {
            $file->open($this->store->createUpload($file->key(), 'application/octet-stream'));
            $this->em->persist($file);
            $this->em->flush();
        } catch (\Throwable $failure) {
            $this->quotas->release($workspace, Quota::STORAGE_BYTES, $size);
            throw $failure;
        }

        return $this->view($file);
    }

    /**
     * One piece of a file being sent, after the one before: every piece is full
     * but the last, which holds the rest. The hash of the pieces goes on with it.
     */
    public function part(CourseFileEntity $file, int $number, string $bytes): void
    {
        $uploadId = $file->getUploadId();
        if ($file->getStatus() !== CourseFileEntity::UPLOADING || $uploadId === null) {
            throw new InvalidArgumentException('This file is already there.');
        }
        $count = self::parts($file->getSize());
        $expected = $number === $count ? $file->getSize() - ($count - 1) * self::PART_BYTES : self::PART_BYTES;
        if ($number !== $file->getReceived() + 1) {
            throw new InvalidArgumentException('Piece ' . ($file->getReceived() + 1) . " of $count is expected.");
        }
        if (strlen($bytes) !== $expected) {
            throw new InvalidArgumentException("Piece $number of $count is $expected bytes.");
        }
        $state = $file->getHashState();
        $hash = $state === null ? hash_init('sha256') : unserialize((string) base64_decode($state, true), ['allowed_classes' => [\HashContext::class]]);
        if (!$hash instanceof \HashContext) {
            throw new InvalidArgumentException('The pieces of this file cannot be followed: send it again.');
        }
        hash_update($hash, $bytes);
        $this->store->uploadPart($file->key(), $uploadId, $number, $bytes);
        // Bytes of its own: kept as text.
        $file->piece(base64_encode(serialize($hash)));
        $this->em->flush();
    }

    /**
     * Every piece there: the file is put together, and what it is read from its first bytes.
     * A file that is not of its kind is thrown away, and its place given back.
     *
     * @return array<string,mixed>
     */
    public function complete(CourseFileEntity $file): array
    {
        if ($file->getStatus() !== CourseFileEntity::UPLOADING) {
            return $this->view($file);
        }
        $uploadId = $file->getUploadId() ?? throw new InvalidArgumentException('This file was not opened.');
        $parts = $this->store->parts($file->key(), $uploadId);
        if (count($parts) !== self::parts($file->getSize()) || array_sum(array_column($parts, 'size')) !== $file->getSize()) {
            throw new InvalidArgumentException('Pieces of this file are missing.');
        }
        $this->store->complete($file->key(), $uploadId, array_map(static fn(array $part): string => $part['etag'], $parts));
        $state = $file->getHashState();
        $hash = $state === null ? null : unserialize((string) base64_decode($state, true), ['allowed_classes' => [\HashContext::class]]);
        if ($hash instanceof \HashContext) {
            $file->digest(hash_final($hash));
        }

        $head = $this->store->stream($file->key(), 'bytes=0-65535');
        $mime = $head === null ? '' : (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($head['body']->getContents());
        $allowed = self::TYPES[$file->getKind()] ?? null;
        if ($mime === '' || ($allowed !== null && !in_array($mime, $allowed, true)) || in_array($mime, self::PROGRAMME_TYPES, true)) {
            $this->remove($file);
            throw new InvalidArgumentException(match ($file->getKind()) {
                CourseFileEntity::VIDEO => 'This file is not a video (MP4, MOV, WEBM or MKV).',
                CourseFileEntity::AUDIO => 'This file is not an audio (MP3, M4A, WAV, OGG or AAC).',
                CourseFileEntity::DOCUMENT => 'This file is not a PDF.',
                default => 'This kind of file is not accepted.',
            });
        }
        $file->received($mime);
        $this->em->flush();

        return $this->view($file);
    }

    /** The file gone, with what pointed at it: its bytes leave the bucket and the count of the company. */
    public function remove(CourseFileEntity $file): void
    {
        if ($file->getUploadId() !== null) {
            $this->store->abort($file->key(), $file->getUploadId());
        }
        $this->store->deletePrefix($file->prefix());
        // A video given up by the worker gave its place back already.
        if ($file->getStatus() !== CourseFileEntity::FAILED) {
            $this->quotas->release($file->getWorkspace(), Quota::STORAGE_BYTES, $file->getSize());
        }
        $this->em->remove($file);
        $this->em->flush();
    }

    /**
     * The bytes of a ready file, whole or one range of them.
     *
     * @return array{body:\Psr\Http\Message\StreamInterface,length:int,range:?string}|null
     */
    public function read(CourseFileEntity $file, ?string $range = null): ?array
    {
        return $this->store->stream($file->key(), $range);
    }

    /** Whether a lesson or a resource still shows this file. */
    public function isUsed(CourseFileEntity $file): bool
    {
        return $this->em->getRepository(LessonEntity::class)->findOneBy(['file' => $file]) !== null
            || $this->em->getRepository(LessonResourceEntity::class)->findOneBy(['file' => $file]) !== null;
    }

    /**
     * Removes files uploaded then abandoned (neither in a lesson nor in a
     * resource) past ORPHAN_HOURS: aborts unfinished multipart uploads, deletes
     * their bucket prefix, and releases the company's storage quota.
     * Across companies: runs from the scheduler with WorkspaceScope disabled.
     */
    public function purgeOrphans(?DateTimeInterface $before = null): int
    {
        if (!$this->store->isConfigured()) {
            return 0;
        }
        $cutoff = $before ?? new DateTimeImmutable(sprintf('-%d hours', self::ORPHAN_HOURS));
        /** @var list<CourseFileEntity> $orphans */
        $orphans = $this->em->createQueryBuilder()
            ->select('f')
            ->from(CourseFileEntity::class, 'f')
            ->where('f.updatedAt < :before')
            ->andWhere('NOT EXISTS (SELECT 1 FROM ' . LessonEntity::class . ' l WHERE l.file = f)')
            ->andWhere('NOT EXISTS (SELECT 1 FROM ' . LessonResourceEntity::class . ' r WHERE r.file = f)')
            ->setParameter('before', $cutoff)
            ->orderBy('f.updatedAt', 'ASC')
            ->setMaxResults(self::PURGE_BATCH)
            ->getQuery()
            ->getResult();

        $removed = 0;
        foreach ($orphans as $file) {
            if ($this->isUsed($file)) {
                continue;
            }
            $this->remove($file);
            $removed++;
        }

        return $removed;
    }

    /** A file of this company by its id. */
    public function find(mixed $id, WorkspaceEntity $workspace): ?CourseFileEntity
    {
        $found = is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? $this->em->find(CourseFileEntity::class, new Id($id)) : null;

        return $found !== null && $found->getWorkspace()->getId()->equals($workspace->getId()) ? $found : null;
    }

    /** @return array<string,mixed> */
    public function view(CourseFileEntity $file): array
    {
        return [
            'id' => (string) $file->getId(),
            'kind' => $file->getKind(),
            'name' => $file->getName(),
            'mime' => $file->getMime(),
            'size' => $file->getSize(),
            'duration_ms' => $file->getDurationMs(),
            'status' => $file->getStatus(),
            'failure_reason' => $file->getFailureReason(),
            'part_size' => self::PART_BYTES,
            'parts' => self::parts($file->getSize()),
        ];
    }

    public static function parts(int $size): int
    {
        return max(1, (int) ceil($size / self::PART_BYTES));
    }

    /** The name says a kind too: checked at once, so that nothing is sent for nothing. */
    private function checkName(CourseFileEntity $file): void
    {
        $extension = strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION));
        $allowed = self::EXTENSIONS[$file->getKind()] ?? null;
        if ($allowed !== null && !in_array($extension, $allowed, true)) {
            throw new InvalidArgumentException('This file is a ' . implode(', ', $allowed) . '.');
        }
        if (in_array($extension, self::PROGRAMMES, true)) {
            throw new InvalidArgumentException('A programme is not accepted as a file of a course.');
        }
    }
}
