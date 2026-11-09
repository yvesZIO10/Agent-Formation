<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Infrastructure\MediaStore;
use Ai\Application\Voice\Voices;
use Ai\Application\Voice\VoiceUnavailable;
use Conversation\Application\ConversationNotes;
use Conversation\Application\ShortTitles;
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
        private Voices $voices,
        private Narrations $narrations,
        private MediaPlayback $playback,
        private CompanyLogos $logos,
        private ShortTitles $titles,
    ) {
    }

    /**
     * The next video to prepare, or to mount with its voice-over (lot 5),
     * taken: a try is counted at once, so two workers never take the same one.
     *
     * @return array<string,mixed>|null
     */
    public function next(): ?array
    {
        $stale = (new DateTimeImmutable())->modify('-' . self::STALE_MINUTES . ' minutes');
        $connection = $this->em->getConnection();
        $waiting = '(status = ? OR (status = ? AND montage = ?)) AND attempts < ? AND (attempts = 0 OR updated_at < ?)';
        $params = [MediaAssetEntity::PROCESSING, MediaAssetEntity::READY, MediaAssetEntity::MONTAGE_PENDING, self::MAX_ATTEMPTS, $stale->format('Y-m-d H:i:s')];
        $candidates = $connection->fetchFirstColumn("SELECT id FROM media_asset WHERE {$waiting} ORDER BY updated_at LIMIT 5", $params);
        foreach ($candidates as $id) {
            $taken = $connection->executeStatement(
                "UPDATE media_asset SET attempts = attempts + 1, updated_at = ? WHERE id = ? AND {$waiting}",
                [(new DateTimeImmutable())->format('Y-m-d H:i:s'), $id, ...$params],
            );
            if ($taken !== 1) {
                continue;
            }
            $asset = $this->em->find(MediaAssetEntity::class, new Id(Uuid::fromBytes((string) $id)->toString()));
            if (!$asset instanceof MediaAssetEntity) {
                continue;
            }
            $this->em->refresh($asset);
            if ($asset->getStatus() === MediaAssetEntity::READY) {
                $montage = $this->montage($asset);
                if ($montage === null) {
                    continue;
                }

                return $montage;
            }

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

    /**
     * A montage to make: the voice tracks first (made here, by the provider
     * of the back office, kept when their text did not change), then what
     * the worker needs. Null when the voice is not there: a try is spent.
     *
     * @return array<string,mixed>|null
     */
    private function montage(MediaAssetEntity $asset): ?array
    {
        try {
            $narration = $this->narrations->prepare($asset);
        } catch (VoiceUnavailable $e) {
            $this->fail($asset, $e->getMessage());

            return null;
        }
        $number = (int) ($asset->getOutput()['montage'] ?? 0) + 1;
        $this->entitle($asset);

        return [
            'id' => (string) $asset->getId(),
            'kind' => 'montage',
            'attempt' => $asset->getAttempts(),
            'prefix' => "m{$number}_",
            'source_url' => $this->store->getUrl($asset->sourceKey(), self::LINK_SECONDS, inside: true),
            'size' => $asset->getSize(),
            'sha256' => $asset->getSha256(),
            // A pause asked after a step (lot 5, E) holds its last image a little longer.
            'chapters' => array_map(static fn(array $c): array => $c + [
                'pause_ms' => (int) ($asset->getNarration()['edits']['pauses'][(string) $c['step']] ?? 0),
            ], $this->filmed($asset)),
            // The title screen, while the introduction is said (lot 5, D).
            'title' => $this->playback->tutorialTitle($asset),
            'logo_url' => $this->logos->workerUrl($asset->getWorkspace(), self::LINK_SECONDS),
            'tracks' => array_map(fn(array $t): array => [
                'part' => $t['part'],
                'step' => $t['step'],
                'duration_ms' => $t['duration_ms'],
                'url' => $this->store->getUrl($t['key'], self::LINK_SECONDS, inside: true),
            ], $narration['tracks']),
        ];
    }

    /**
     * A request asked without a conversation gets a short title from Claude
     * once, for its title screen and its guide: its sentence is too long.
     */
    private function entitle(MediaAssetEntity $asset): void
    {
        $request = $asset->getTrainingRequest();
        if ($request->getTitle() === null && $this->playback->conversationTitle($request) === '') {
            $request->entitle($this->titles->ofTutorial($request->getPrompt()));
            $this->em->flush();
        }
    }

    /**
     * The chapters of the filmed video: a montage always starts from them,
     * never from a previous montage.
     *
     * @return list<array<string,int>>
     */
    private function filmed(MediaAssetEntity $asset): array
    {
        return $asset->getNarration()['filmed'] ?? $asset->getChapters();
    }

    public function find(string $id): ?MediaAssetEntity
    {
        if (!preg_match('/\A[0-9a-f-]{36}\z/i', $id)) {
            return null;
        }
        $asset = $this->em->find(MediaAssetEntity::class, new Id($id));
        if (!$asset instanceof MediaAssetEntity) {
            return null;
        }
        $mounting = $asset->getStatus() === MediaAssetEntity::READY && $asset->getMontage() === MediaAssetEntity::MONTAGE_PENDING;

        return $asset->getStatus() === MediaAssetEntity::PROCESSING || $mounting ? $asset : null;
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
        $output = $this->output($asset, $made);
        $duration = is_int($made['duration_ms'] ?? null) && $made['duration_ms'] > 0 ? $made['duration_ms'] : $asset->getDurationMs();
        $encrypted = $this->encrypter->encrypt($key, self::keyContext($asset));

        if ($asset->getStatus() === MediaAssetEntity::READY) {
            $this->completeMontage($asset, $made, $output, $encrypted, $duration);

            return;
        }
        $asset->ready($output, $encrypted, $duration);
        $this->entitle($asset);
        // The voice-over comes next, when one is set and the tutorial has something to say.
        if ($this->voices->current()->isConfigured() && $this->narrations->parts($asset) !== []) {
            $asset->queueMontage();
        }
        $this->em->flush();
        $this->notes->videoReady($asset->getTrainingRequest(), $asset->getMontage() === MediaAssetEntity::MONTAGE_PENDING);
    }

    /**
     * The montage made: its chapters and where each voice starts (the
     * subtitles) are checked, then replace the filmed ones. The filmed
     * chapters are kept aside: the next montage starts from them.
     *
     * @param array<string,mixed> $made
     * @param array<string,mixed> $output
     */
    private function completeMontage(MediaAssetEntity $asset, array $made, array $output, string $encrypted, int $duration): void
    {
        $steps = count($asset->getScenario()?->getScenario()['etapes'] ?? []);
        $chapters = MediaAssets::chapters($made['chapters'] ?? null, $duration, $steps);
        $placements = [];
        foreach (is_array($made['placements'] ?? null) ? $made['placements'] : [] as $p) {
            $part = is_array($p) ? ($p['part'] ?? null) : null;
            $start = is_array($p) ? ($p['start_ms'] ?? null) : null;
            $length = is_array($p) ? ($p['duration_ms'] ?? null) : null;
            $step = is_array($p) ? ($p['step'] ?? null) : null;
            $valid = in_array($part, ['introduction', 'step', 'conclusion'], true) && is_int($start) && is_int($length)
                && $start >= 0 && $length > 0 && $start + $length <= $duration + 1000 && ($step === null || is_int($step));
            if (!$valid) {
                throw new InvalidArgumentException('A voice is placed by its part, its start and its length, inside the video.');
            }
            $placements[] = ['part' => $part, 'step' => $step, 'start_ms' => $start, 'duration_ms' => $length];
        }
        $narration = $asset->getNarration() ?? [];
        $asset->narrate(['filmed' => $this->filmed($asset), 'placements' => $placements] + $narration);
        $number = (int) ($asset->getOutput()['montage'] ?? 0) + 1;
        $asset->remount(['montage' => $number] + $output, $encrypted, $duration, $chapters);
        $this->em->flush();
        $this->notes->montageReady($asset->getTrainingRequest());
    }

    /**
     * The playlists, poster and thumbnails the worker names: every playlist
     * must be in the bucket.
     *
     * @param array<string,mixed> $made untrusted
     * @return array<string,mixed>
     */
    private function output(MediaAssetEntity $asset, array $made): array
    {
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
        // One image per step: a small one for the chapters, a large one for the written guide (lot 5, D).
        $images = static function (mixed $list) use ($file): array {
            $kept = [];
            foreach (is_array($list) ? $list : [] as $step => $name) {
                if ($file($name) !== null) {
                    $kept[(string) (int) $step] = $name;
                }
            }

            return $kept;
        };

        return [
            'renditions' => $renditions,
            'poster' => $file($made['poster'] ?? null),
            'thumbnails' => $images($made['thumbnails'] ?? null),
            'guide' => $images($made['guide'] ?? null),
        ];
    }

    /** A try that failed: another one later, or the end after the last. */
    public function fail(MediaAssetEntity $asset, string $reason): void
    {
        if ($asset->getStatus() === MediaAssetEntity::READY && $asset->getAttempts() >= self::MAX_ATTEMPTS) {
            // The montage gives up; the video stays playable, as it was filmed.
            $asset->montageFailed();
            $this->em->flush();
            $this->notes->montageFailed($asset->getTrainingRequest(), $reason);

            return;
        }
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
            ->where('(a.status = :processing AND a.attempts >= :max AND a.updatedAt < :stale) OR (a.status = :uploading AND a.updatedAt < :abandoned)'
                . ' OR (a.status = :ready AND a.montage = :pending AND a.attempts >= :max AND a.updatedAt < :stale)')
            ->setParameter('processing', MediaAssetEntity::PROCESSING)
            ->setParameter('ready', MediaAssetEntity::READY)
            ->setParameter('pending', MediaAssetEntity::MONTAGE_PENDING)
            ->setParameter('uploading', MediaAssetEntity::UPLOADING)
            ->setParameter('max', self::MAX_ATTEMPTS)
            ->setParameter('stale', $stale)
            ->setParameter('abandoned', $abandoned)
            ->getQuery()->getResult();
        foreach ($assets as $asset) {
            if ($asset->getStatus() === MediaAssetEntity::READY) {
                $asset->montageFailed();
                $this->notes->montageFailed($asset->getTrainingRequest(), "le montage n'a pas abouti");
                $retired++;
                continue;
            }
            $reason = $asset->getStatus() === MediaAssetEntity::UPLOADING
                ? "La vidéo n'est jamais arrivée du poste."
                : "La préparation de la vidéo n'a pas abouti.";
            $this->media->fail($asset, $reason);
            $this->notes->videoFailed($asset->getTrainingRequest(), $reason);
            $retired++;
        }
        $this->em->flush();

        return $retired;
    }

    public static function keyContext(MediaAssetEntity $asset): string
    {
        return 'media_key:' . $asset->getId();
    }
}
