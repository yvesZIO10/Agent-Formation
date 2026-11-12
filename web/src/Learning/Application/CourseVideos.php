<?php

declare(strict_types=1);

namespace Learning\Application;

use Agent\Application\MediaJobs;
use Agent\Application\MediaPlayback;
use Agent\Infrastructure\MediaStore;
use Billing\Application\Services\QuotaService;
use Billing\Domain\ValueObjects\Quota;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseFileEntity;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Crypto\EncrypterInterface;

/**
 * The videos a creator sends for a course (lot 6, palier 1), prepared by the
 * media worker as the videos of the agent: the same job, the same encrypted
 * HLS. The worker is not told the difference: it downloads a source of a
 * known size and hash, and gives back renditions and a key. Then the
 * platform serves them as it serves a tutorial: playlists rewritten with
 * short links, the key from the platform only.
 */
class CourseVideos
{
    public function __construct(
        private EntityManagerInterface $em,
        private MediaStore $store,
        private EncrypterInterface $encrypter,
        private QuotaService $quotas,
    ) {
    }

    /**
     * The next video to prepare, taken: a try is counted at once, so two workers never take the same one.
     *
     * @return array<string,mixed>|null
     */
    public function next(): ?array
    {
        $stale = (new DateTimeImmutable())->modify('-' . MediaJobs::STALE_MINUTES . ' minutes')->format('Y-m-d H:i:s');
        $connection = $this->em->getConnection();
        $waiting = 'kind = ? AND status = ? AND attempts < ? AND (attempts = 0 OR updated_at < ?)';
        $params = [CourseFileEntity::VIDEO, CourseFileEntity::PROCESSING, MediaJobs::MAX_ATTEMPTS, $stale];
        foreach ($connection->fetchFirstColumn("SELECT id FROM course_file WHERE {$waiting} ORDER BY updated_at LIMIT 5", $params) as $id) {
            $taken = $connection->executeStatement(
                "UPDATE course_file SET attempts = attempts + 1, updated_at = ? WHERE id = ? AND {$waiting}",
                [(new DateTimeImmutable())->format('Y-m-d H:i:s'), $id, ...$params],
            );
            if ($taken !== 1) {
                continue;
            }
            $file = $this->em->find(CourseFileEntity::class, new Id(Uuid::fromBytes((string) $id)->toString()));
            if (!$file instanceof CourseFileEntity) {
                continue;
            }
            $this->em->refresh($file);

            return [
                'id' => (string) $file->getId(),
                'attempt' => $file->getAttempts(),
                'source_url' => $this->store->getUrl($file->key(), MediaJobs::LINK_SECONDS, inside: true),
                'size' => $file->getSize(),
                'sha256' => $file->getSha256(),
                'duration_ms' => $file->getDurationMs() ?? 0,
                'chapters' => [],
            ];
        }

        return null;
    }

    /** A video the worker is preparing, by its id. */
    public function find(string $id): ?CourseFileEntity
    {
        $file = preg_match('/\A[0-9a-f-]{36}\z/i', $id) === 1 ? $this->em->find(CourseFileEntity::class, new Id($id)) : null;

        return $file instanceof CourseFileEntity && $file->getKind() === CourseFileEntity::VIDEO && $file->getStatus() === CourseFileEntity::PROCESSING
            ? $file
            : null;
    }

    /**
     * Links to write what the worker made, under the prefix of this video only, never over its source.
     *
     * @param mixed $files untrusted
     * @return array<string,string>
     */
    public function uploads(CourseFileEntity $file, mixed $files): array
    {
        if (!is_array($files) || !array_is_list($files) || $files === [] || count($files) > MediaJobs::MAX_FILES) {
            throw new InvalidArgumentException('A list of file names is expected.');
        }
        $urls = [];
        foreach ($files as $name) {
            if (!is_string($name) || preg_match(MediaJobs::FILE_NAME, $name) !== 1) {
                throw new InvalidArgumentException('A file name is made of lowercase letters, digits, dots, dashes and underscores.');
            }
            $urls[$name] = $this->store->putUrl($file->prefix() . 'hls/' . $name, MediaJobs::LINK_SECONDS);
        }

        return $urls;
    }

    /**
     * What the worker made: every playlist it names must be in the bucket.
     *
     * @param array<string,mixed> $made untrusted
     */
    public function complete(CourseFileEntity $file, array $made): void
    {
        $key = base64_decode((string) ($made['key'] ?? ''), true);
        if ($key === false || strlen($key) !== 16) {
            throw new InvalidArgumentException('The key of the segments is 16 bytes, in base64.');
        }
        $renditions = [];
        foreach (is_array($made['renditions'] ?? null) ? $made['renditions'] : [] as $r) {
            $name = is_array($r) ? ($r['playlist'] ?? null) : null;
            $height = is_array($r) ? ($r['height'] ?? null) : null;
            if (!is_string($name) || preg_match(MediaJobs::FILE_NAME, $name) !== 1 || !str_ends_with($name, '.m3u8') || !is_int($height) || $height < 1) {
                throw new InvalidArgumentException('A rendition names its playlist and its height.');
            }
            if ($this->store->size($file->prefix() . 'hls/' . $name) === null) {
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
        $poster = is_string($made['poster'] ?? null) && preg_match(MediaJobs::FILE_NAME, $made['poster']) === 1 ? $made['poster'] : null;
        $duration = is_int($made['duration_ms'] ?? null) && $made['duration_ms'] > 0 ? $made['duration_ms'] : (int) $file->getDurationMs();

        $file->prepared(['renditions' => $renditions, 'poster' => $poster], $this->encrypter->encrypt($key, self::keyContext($file)), $duration);
        $this->em->flush();
    }

    /** A try that failed: another one at once, or, after the last, the video is given up and its place given back. */
    public function fail(CourseFileEntity $file, string $reason): void
    {
        if ($file->getAttempts() >= MediaJobs::MAX_ATTEMPTS) {
            $this->store->deletePrefix($file->prefix());
            $this->quotas->release($file->getWorkspace(), Quota::STORAGE_BYTES, $file->getSize());
            $file->failed($reason);
            $this->em->flush();

            return;
        }
        $this->em->getConnection()->executeStatement(
            'UPDATE course_file SET updated_at = ? WHERE id = ?',
            ['2000-01-01 00:00:00', $file->getId()->getValue()->getBytes()],
        );
    }

    /** The playlist of the heights, each named by its playlist. */
    public function master(CourseFileEntity $file): string
    {
        $lines = ['#EXTM3U', '#EXT-X-VERSION:3'];
        foreach ($file->getOutput()['renditions'] ?? [] as $r) {
            $resolution = $r['width'] > 0 ? ",RESOLUTION={$r['width']}x{$r['height']}" : '';
            $lines[] = '#EXT-X-STREAM-INF:BANDWIDTH=' . max(1, (int) $r['bandwidth']) . $resolution;
            $lines[] = basename((string) $r['playlist'], '.m3u8');
        }

        return implode("\n", $lines) . "\n";
    }

    /** A height's playlist, its segments signed, its key served by the platform. Null for an unknown one. */
    public function rendition(CourseFileEntity $file, string $name, string $keyUrl): ?string
    {
        if (!in_array("{$name}.m3u8", array_column($file->getOutput()['renditions'] ?? [], 'playlist'), true)) {
            return null;
        }
        $lines = [];
        foreach (preg_split('/\R/', $this->store->read($file->prefix() . "hls/{$name}.m3u8")) ?: [] as $line) {
            $line = trim($line);
            if (str_starts_with($line, '#EXT-X-KEY')) {
                $line = (string) preg_replace('/URI="[^"]*"/', 'URI="' . $keyUrl . '"', $line);
            } elseif ($line !== '' && !str_starts_with($line, '#')) {
                // Only the segments of this video, by name: nothing in a playlist points elsewhere.
                if (preg_match(MediaJobs::FILE_NAME, $line) !== 1) {
                    continue;
                }
                $line = $this->store->getUrl($file->prefix() . 'hls/' . $line, MediaPlayback::LINK_SECONDS);
            }
            $lines[] = $line;
        }

        return implode("\n", $lines) . "\n";
    }

    /** The 16 bytes that open the segments. */
    public function key(CourseFileEntity $file): string
    {
        return $this->encrypter->decrypt((string) $file->getHlsKey(), self::keyContext($file));
    }

    /** A short link to the image of a prepared video. */
    public function posterUrl(CourseFileEntity $file): ?string
    {
        $poster = $file->getOutput()['poster'] ?? null;

        return $file->isReady() && is_string($poster) ? $this->store->getUrl($file->prefix() . 'hls/' . $poster, MediaPlayback::LINK_SECONDS) : null;
    }

    public static function keyContext(CourseFileEntity $file): string
    {
        return 'course_video_key:' . $file->getId();
    }
}
