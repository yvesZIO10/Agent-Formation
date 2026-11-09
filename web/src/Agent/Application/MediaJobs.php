<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Infrastructure\MediaStore;
use Conversation\Application\ConversationNotes;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Crypto\EncrypterInterface;

/**
 * The work of the media worker, one video at a time: take the oldest video
 * waiting, give it links to write what it makes, then record what it made.
 * The AES key of the segments is kept encrypted, and never leaves the
 * platform except to a member allowed to play the video.
 */
class MediaJobs
{
    /** Three tries; a try that says nothing for 30 minutes counts as failed. */
    public const MAX_ATTEMPTS = 3;
    public const STALE_MINUTES = 30;
    public const MAX_FILES = 3000;
    public const FILE_NAME = '/\A[a-z0-9][a-z0-9_.-]{0,63}\z/';
    private const LINK_SECONDS = 3600;

    public function __construct(
        private EntityManagerInterface $em,
        private MediaStore $store,
        private MediaAssets $media,
        private EncrypterInterface $encrypter,
        private ConversationNotes $notes,
    ) {
    }

    /**
     * The next video to prepare, taken: a try is counted at once, so two
     * workers never take the same one.
     *
     * @return array<string,mixed>|null
     */
    public function next(): ?array
    {
        $stale = (new DateTimeImmutable())->modify('-' . self::STALE_MINUTES . ' minutes');
        $connection = $this->em->getConnection();
        $candidates = $connection->fetchFirstColumn(
            'SELECT id FROM media_asset WHERE status = ? AND attempts < ? AND (attempts = 0 OR updated_at < ?) ORDER BY updated_at LIMIT 5',
            [MediaAssetEntity::PROCESSING, self::MAX_ATTEMPTS, $stale->format('Y-m-d H:i:s')],
        );
        foreach ($candidates as $id) {
            $taken = $connection->executeStatement(
                'UPDATE media_asset SET attempts = attempts + 1, updated_at = ? WHERE id = ? AND status = ? AND attempts < ? AND (attempts = 0 OR updated_at < ?)',
                [(new DateTimeImmutable())->format('Y-m-d H:i:s'), $id, MediaAssetEntity::PROCESSING, self::MAX_ATTEMPTS, $stale->format('Y-m-d H:i:s')],
            );
            if ($taken !== 1) {
                continue;
            }
            $asset = $this->em->find(MediaAssetEntity::class, new Id(Uuid::fromBytes((string) $id)->toString()));
            if (!$asset instanceof MediaAssetEntity) {
                continue;
            }
            $this->em->refresh($asset);

            return [
                'id' => (string) $asset->getId(),
                'attempt' => $asset->getAttempts(),
                'source_url' => $this->store->getUrl($asset->sourceKey(), self::LINK_SECONDS, inside: true),
                'size' => $asset->getSize(),
                'sha256' => $asset->getSha256(),
                'duration_ms' => $asset->getDurationMs(),
                'chapters' => $asset->getChapters(),
            ];
        }

        return null;
    }

    public function find(string $id): ?MediaAssetEntity
    {
        if (!preg_match('/\A[0-9a-f-]{36}\z/i', $id)) {
            return null;
        }
        $asset = $this->em->find(MediaAssetEntity::class, new Id($id));

        return $asset instanceof MediaAssetEntity && $asset->getStatus() === MediaAssetEntity::PROCESSING ? $asset : null;
    }

    /**
     * Links to write the files of a video, under its own prefix only.
     *
     * @param mixed $files untrusted
     * @return array<string,string>
     */
    public function uploads(MediaAssetEntity $asset, mixed $files): array
    {
        if (!is_array($files) || !array_is_list($files) || $files === [] || count($files) > self::MAX_FILES) {
            throw new InvalidArgumentException('A list of file names is expected.');
        }
        $urls = [];
        foreach ($files as $name) {
            if (!is_string($name) || preg_match(self::FILE_NAME, $name) !== 1 || $name === 'source.mp4') {
                throw new InvalidArgumentException('A file name is made of lowercase letters, digits, dots, dashes and underscores.');
            }
            $urls[$name] = $this->store->putUrl($asset->prefix() . 'hls/' . $name, self::LINK_SECONDS);
        }

        return $urls;
    }

    /**
     * What the worker made: every playlist it names must be in the bucket.
     *
     * @param array<string,mixed> $made untrusted
     */
    public function complete(MediaAssetEntity $asset, array $made): void
    {
        $key = base64_decode((string) ($made['key'] ?? ''), true);
        if ($key === false || strlen($key) !== 16) {
            throw new InvalidArgumentException('The key of the segments is 16 bytes, in base64.');
        }
        $renditions = [];
        foreach (is_array($made['renditions'] ?? null) ? $made['renditions'] : [] as $r) {
            $name = is_array($r) ? ($r['playlist'] ?? null) : null;
            $height = is_array($r) ? ($r['height'] ?? null) : null;
            if (!is_string($name) || preg_match(self::FILE_NAME, $name) !== 1 || !str_ends_with($name, '.m3u8') || !is_int($height) || $height < 1) {
                throw new InvalidArgumentException('A rendition names its playlist and its height.');
            }
            if ($this->store->size($asset->prefix() . 'hls/' . $name) === null) {
                throw new InvalidArgumentException("The playlist {$name} is not in the storage.");
            }
            $renditions[] = [
                'playlist' => $name,
                'height' => $height,
                'width' => is_int($r['width'] ?? null) ? $r['width'] : 0,
                'bandwidth' => is_int($r['bandwidth'] ?? null) ? $r['bandwidth'] : 0,
            ];
        }
        if ($renditions === []) {
            throw new InvalidArgumentException('At least one rendition.');
        }
        usort($renditions, static fn(array $a, array $b): int => $b['height'] <=> $a['height']);
        $file = static fn(mixed $name): ?string => is_string($name) && preg_match(self::FILE_NAME, $name) === 1 ? $name : null;
        $thumbnails = [];
        foreach (is_array($made['thumbnails'] ?? null) ? $made['thumbnails'] : [] as $step => $name) {
            if ($file($name) !== null) {
                $thumbnails[(string) (int) $step] = $name;
            }
        }
        $duration = is_int($made['duration_ms'] ?? null) && $made['duration_ms'] > 0 ? $made['duration_ms'] : $asset->getDurationMs();

        $asset->ready(
            ['renditions' => $renditions, 'poster' => $file($made['poster'] ?? null), 'thumbnails' => $thumbnails],
            $this->encrypter->encrypt($key, self::keyContext($asset)),
            $duration,
        );
        $this->em->flush();
        $this->notes->videoReady($asset->getTrainingRequest());
    }

    /** A try that failed: another one later, or the end after the last. */
    public function fail(MediaAssetEntity $asset, string $reason): void
    {
        if ($asset->getAttempts() >= self::MAX_ATTEMPTS) {
            $this->media->fail($asset, $reason);
            $this->notes->videoFailed($asset->getTrainingRequest(), $reason);

            return;
        }
        // Retried at once by the next call, not after the 30 minutes of a silent try.
        $this->em->getConnection()->executeStatement(
            'UPDATE media_asset SET updated_at = ? WHERE id = ?',
            ['2000-01-01 00:00:00', $asset->getId()->getValue()->getBytes()],
        );
    }

    /**
     * Videos that will not come: a last try silent for 30 minutes, or an
     * upload abandoned for a week. Their quota comes back.
     */
    public function retire(): int
    {
        $retired = 0;
        $stale = (new DateTimeImmutable())->modify('-' . self::STALE_MINUTES . ' minutes');
        $abandoned = (new DateTimeImmutable())->modify('-7 days');
        $assets = $this->em->createQueryBuilder()
            ->select('a')->from(MediaAssetEntity::class, 'a')
            ->where('(a.status = :processing AND a.attempts >= :max AND a.updatedAt < :stale) OR (a.status = :uploading AND a.updatedAt < :abandoned)')
            ->setParameter('processing', MediaAssetEntity::PROCESSING)
            ->setParameter('uploading', MediaAssetEntity::UPLOADING)
            ->setParameter('max', self::MAX_ATTEMPTS)
            ->setParameter('stale', $stale)
            ->setParameter('abandoned', $abandoned)
            ->getQuery()->getResult();
        foreach ($assets as $asset) {
            $reason = $asset->getStatus() === MediaAssetEntity::UPLOADING
                ? "La vidéo n'est jamais arrivée du poste."
                : "La préparation de la vidéo n'a pas abouti.";
            $this->media->fail($asset, $reason);
            $this->notes->videoFailed($asset->getTrainingRequest(), $reason);
            $retired++;
        }

        return $retired;
    }

    public static function keyContext(MediaAssetEntity $asset): string
    {
        return 'media_key:' . $asset->getId();
    }
}
