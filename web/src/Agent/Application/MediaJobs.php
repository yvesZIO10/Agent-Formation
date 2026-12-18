<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TutorialReplayEntity;
use Agent\Infrastructure\MediaStore;
use Ai\Application\Voice\Voices;
use Ai\Application\Voice\VoiceUnavailable;
use Conversation\Application\ConversationNotes;
use Conversation\Application\PostProductionDirector;
use Conversation\Application\ShortTitles;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use InvalidArgumentException;
use Learning\Application\SimulationBuilder;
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
    public const LINK_SECONDS = 3600;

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
        private GuidePages $pages,
        private VoiceOverTexts $texts,
        private WorkspaceScope $scope,
        private ?PostProductionDirector $postProd = null,
        private ?SimulationBuilder $simulationBuilder = null,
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
        // A video to prepare, a montage to make, a 2D lesson to render, or a guide to render once no montage waits.
        // A preview of a retouch or 2D draft goes before all (23/11): it takes seconds, and the creator waits for it.
        $waiting = '(status = ? OR (status = ? AND retouch = ?) OR (status = ? AND (montage = ? OR retouch = ?)) OR (status = ? AND (montage IS NULL OR montage <> ?) AND render = ?))'
            . ' AND attempts < ? AND (attempts = 0 OR updated_at < ?)';
        $params = [
            MediaAssetEntity::PROCESSING, MediaAssetEntity::UPLOADING, MediaAssetEntity::RENDER_PENDING,
            MediaAssetEntity::READY, MediaAssetEntity::MONTAGE_PENDING, MediaAssetEntity::RENDER_PENDING,
            MediaAssetEntity::READY, MediaAssetEntity::MONTAGE_PENDING, MediaAssetEntity::RENDER_PENDING,
            self::MAX_ATTEMPTS, $stale->format('Y-m-d H:i:s'),
        ];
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
            if (self::isPreviewing($asset)) {
                return $asset->is2d() ? $this->preview2d($asset) : $this->previewing($asset);
            }
            // A film of the studio is already rendered: it is prepared from its MP4, like a filmed video.
            if ($asset->is2d() && !$asset->isFilm()) {
                return $this->render2d($asset);
            }
            if ($asset->getStatus() === MediaAssetEntity::READY) {
                if ($asset->getMontage() !== MediaAssetEntity::MONTAGE_PENDING) {
                    return $this->rendering($asset);
                }
                $montage = $this->montage($asset);
                if ($montage === null) {
                    continue;
                }

                return $montage;
            }

            if (self::isSplicing($asset)) {
                $splice = $this->spliceJob($asset);
                if ($splice === null) {
                    continue;
                }

                return $splice;
            }

            $job = [
                'id' => (string) $asset->getId(),
                'attempt' => $asset->getAttempts(),
                'source_url' => $this->store->getUrl($asset->sourceKey(), self::LINK_SECONDS, inside: true),
                'size' => $asset->getSize(),
                'sha256' => $asset->getSha256(),
                'duration_ms' => $asset->getDurationMs(),
                'chapters' => $asset->getChapters(),
            ];
            if ($this->store->size($asset->cursorKey()) !== null) {
                $job['openscreen_cursor_url'] = $this->store->getUrl($asset->cursorKey(), self::LINK_SECONDS, inside: true);
                $job['openscreen_source_upload_url'] = $this->store->putUrl($asset->sourceKey(), self::LINK_SECONDS);
            }

            return $job;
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
        $kept = Narrations::kept($asset, $this->filmed($asset));
        $visualEffects = VisualEffects::forWorker($asset, $kept);
        $audioMix = self::audioMix($asset);
        $keepOriginalOnly = ($audioMix['mode'] ?? null) === Narrations::AUDIO_KEEP_ORIGINAL;
        $tracks = [];
        if (!$keepOriginalOnly) {
            try {
                // The worker works for every company: the one of the video pays its voice (crédit unifié).
                $narration = $this->scope->within($asset->getWorkspace(), fn(): array => $this->narrations->prepare($asset));
                $tracks = array_map(fn(array $t): array => [
                    'part' => $t['part'],
                    'step' => $t['step'],
                    'text' => $t['text'],
                    'duration_ms' => $t['duration_ms'],
                    'url' => $this->store->getUrl($t['key'], self::LINK_SECONDS, inside: true),
                ], $narration['tracks']);
            } catch (VoiceUnavailable $e) {
                if ($visualEffects === null && !$asset->isIngested()) {
                    $this->fail($asset, $e->getMessage());

                    return null;
                }
                if ($asset->isIngested() && $audioMix !== null) {
                    $audioMix['mode'] = Narrations::AUDIO_KEEP_ORIGINAL;
                }
            }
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
            ], $kept),
            // The retouches of 23/11: the pace of the voice, and its subtitles burned in when the creator wants them so.
            'tempo' => Narrations::tempo($asset),
            'captions' => Captions::of($asset)['burned'] ? Captions::forWorker(Captions::of($asset)) : null,
            // The title screen, while the introduction is said (lot 5, D; HyperFrames animated intro/outro in PR 3).
            'title' => $this->playback->tutorialTitle($asset),
            'logo_url' => $this->logos->workerUrl($asset->getWorkspace(), self::LINK_SECONDS),
            'brand' => self::brand($asset),
            'visual_effects' => $visualEffects,
            'openscreen_framed' => $this->store->size($asset->cursorKey()) !== null
                || !empty($asset->getNarration()['video_vision']['openscreen_cursor'])
                || !empty($asset->getNarration()['openscreen']),
            'audio_mix' => $audioMix,
            'music_track' => $this->musicTrack($asset),
            'telemetry_url' => $this->telemetryUrl($asset),
            'tracks' => $tracks,
        ];
    }

    /**
     * Builds the field/machine audio ducking payload for `media-worker` (Step 3).
     *
     * @return array<string,mixed>|null
     */
    private static function audioMix(MediaAssetEntity $asset): ?array
    {
        $mode = Narrations::audioMode($asset);
        if ($mode === Narrations::AUDIO_REPLACE && !$asset->isIngested()) {
            return null;
        }

        $vv = is_array($asset->getNarration()['video_vision'] ?? null) ? $asset->getNarration()['video_vision'] : [];
        $highlights = [];
        foreach (is_array($vv['audio_highlights'] ?? null) ? $vv['audio_highlights'] : [] as $h) {
            if (!is_array($h) || !is_numeric($h['at_ms'] ?? null)) {
                continue;
            }
            $start = max(0, (int) round((float) $h['at_ms']));
            $end = is_numeric($h['end_ms'] ?? null) ? max($start + 250, (int) round((float) $h['end_ms'])) : $start + 600;
            $highlights[] = [
                'start_ms' => $start,
                'end_ms' => $end,
                'kind' => is_string($h['kind'] ?? null) ? $h['kind'] : 'other',
            ];
        }
        $keepSteps = array_values(array_unique(array_filter(
            array_map('intval', is_array($vv['keep_original_audio_steps'] ?? null) ? $vv['keep_original_audio_steps'] : []),
            static fn(int $n): bool => $n > 0,
        )));

        return [
            'mode' => $mode,
            'duck_gain' => 0.18,
            'idle_gain' => 0.65,
            'highlight_gain' => 0.95,
            'highlights' => array_slice($highlights, 0, 24),
            'keep_original_steps' => $keepSteps,
        ];
    }

    /**
     * The guide to render (retours d'essai du 10/11): the pages Chromium opens, by signed paths the worker puts its
     * own address in front of, then an animation per step, from the filmed video, in the frame of its background.
     *
     * @return array<string,mixed>
     */
    private function rendering(MediaAssetEntity $asset): array
    {
        $version = (int) ($asset->getPresentation()['version'] ?? 0) + 1;
        $prefix = "r{$version}_";
        $steps = array_keys($this->pages->document($asset, true)['steps']);
        $page = static fn(string $name, string $of, string $format, int $width = 0, int $height = 0): array => array_filter(
            ['name' => $prefix . $name, 'path' => RenderLinks::path($asset, $of), 'format' => $format, 'width' => $width, 'height' => $height],
            static fn(mixed $v): bool => $v !== 0,
        );
        $f = GuidePages::CLIP_FRAME;
        $pages = [$page('guide.pdf', 'guide', 'pdf'), $page('slides.pdf', 'slides', 'pdf'), $page('mask.png', 'mask', 'png', $f['width'], $f['height'])];
        $clips = [];
        $filmed = [];
        foreach ($this->filmed($asset) as $c) {
            $filmed[$c['step']] = $c;
        }
        foreach ($steps as $n) {
            $pages[] = $page("step_{$n}.png", "step-{$n}", 'png', 1600, 1000);
            $pages[] = $page("background_{$n}.png", "background-{$n}", 'png', 1600, 1000);
            if (isset($filmed[$n])) {
                $clips[] = [
                    'name' => "{$prefix}clip_{$n}.mp4",
                    'start_ms' => $filmed[$n]['start_ms'],
                    'end_ms' => $filmed[$n]['end_ms'],
                    'background' => "{$prefix}background_{$n}.png",
                    'mask' => "{$prefix}mask.png",
                    'frame' => ['x' => $f['x'], 'y' => $f['y'], 'width' => $f['width'], 'height' => $f['height']],
                ];
            }
        }
        $source = $this->store->getUrl($asset->sourceKey(), self::LINK_SECONDS, inside: true);

        return [
            'id' => (string) $asset->getId(),
            'kind' => 'render',
            'attempt' => $asset->getAttempts(),
            'version' => $version,
            'prefix' => $prefix,
            // Chromium resolves nothing else: the platform and the storage, from inside.
            'hosts' => array_values(array_unique(array_filter(['app', (string) parse_url($source, PHP_URL_HOST)]))),
            'pages' => $pages,
            'clips' => $clips,
            'source_url' => $source,
            'size' => $asset->getSize(),
            'sha256' => $asset->getSha256(),
        ];
    }

    private static function isSplicing(MediaAssetEntity $asset): bool
    {
        return $asset->getStatus() === MediaAssetEntity::PROCESSING
            && is_array($asset->getNarration()['splice'] ?? null);
    }

    /**
     * Builds a `splice_chapters` worker job (Lot 8, PR 2): hands the worker the untouched base master,
     * the newly filmed partial chapters, and a signed PUT URL to write back the spliced full master.
     *
     * @return array<string,mixed>|null
     */
    private function spliceJob(MediaAssetEntity $asset): ?array
    {
        $splice = $asset->getNarration()['splice'] ?? null;
        $baseId = is_array($splice) && is_string($splice['base_asset_id'] ?? null) ? $splice['base_asset_id'] : '';
        $base = preg_match('/\A[0-9a-f-]{36}\z/i', $baseId) === 1
            ? $this->em->find(MediaAssetEntity::class, new Id($baseId))
            : null;
        if (!$base instanceof MediaAssetEntity) {
            $this->fail($asset, "La vidéo d'origine est introuvable pour l'assemblage partiel.");

            return null;
        }
        $baseChapters = $this->filmed($base);

        return [
            'id' => (string) $asset->getId(),
            'kind' => 'splice_chapters',
            'attempt' => $asset->getAttempts(),
            'base_source_url' => $this->store->getUrl($base->sourceKey(), self::LINK_SECONDS, inside: true),
            'base_size' => $base->getSize(),
            'base_sha256' => $base->getSha256(),
            'base_chapters' => $baseChapters,
            'patch_source_url' => $this->store->getUrl($asset->sourceKey(), self::LINK_SECONDS, inside: true),
            'patch_size' => $asset->getSize(),
            'patch_sha256' => $asset->getSha256(),
            'patch_chapters' => is_array($splice['recorded_chapters'] ?? null) ? $splice['recorded_chapters'] : $asset->getChapters(),
            'merged_source_upload_url' => $this->store->putUrl($asset->sourceKey(), self::LINK_SECONDS),
        ];
    }

    /** The guide of this video waits for its rendering, and no montage comes first. */
    private static function isRendering(MediaAssetEntity $asset): bool
    {
        return $asset->getStatus() === MediaAssetEntity::READY && $asset->getMontage() !== MediaAssetEntity::MONTAGE_PENDING
            && $asset->getRender() === MediaAssetEntity::RENDER_PENDING && !self::isPreviewing($asset);
    }

    private static function isPreviewing(MediaAssetEntity $asset): bool
    {
        return in_array($asset->getStatus(), [MediaAssetEntity::READY, MediaAssetEntity::UPLOADING], true)
            && $asset->getRetouch() === MediaAssetEntity::RENDER_PENDING;
    }

    /** @return array{accent:string,background:string,text:string} */
    private static function brand(MediaAssetEntity $asset): array
    {
        $a = $asset->getWorkspace()->getAppearance();
        $accent = is_string($a['accent'] ?? null) && preg_match('/\A#[0-9a-f]{6}\z/i', $a['accent']) === 1 ? $a['accent'] : '#FA5D19';

        return [
            'accent' => $accent,
            'background' => '#F8F7F4',
            'text' => '#111111',
        ];
    }

    /**
     * Audio-First timing (PR 3): synthesizes the voice-over tracks first (cached by SHA-256),
     * then computes the exact start/duration of every scene so HyperFrames renders at the exact
     * voice duration with ZERO freeze-frames.
     *
     * @return array{total_ms:int,chapters:list<array{step:int,start_ms:int,end_ms:int}>,tracks:list<array<string,mixed>>,audio_timing:array<string,mixed>,word_timings:?array<mixed>}
     */
    private function audioFirst2d(MediaAssetEntity $asset): array
    {
        $narration = $asset->getNarration() ?? [];
        $comp = is_array($narration['composition'] ?? null) ? $narration['composition'] : [];
        $tempo = Narrations::tempo($asset);

        // When `prepare_voiceover` already locked Whisper-aligned voice tracks, preserve their exact millisecond start_ms!
        if (($narration['voiceover_locked'] ?? false) === true && is_array($narration['tracks'] ?? null) && $narration['tracks'] !== []) {
            $tracks = [];
            $scenesTiming = [];
            $chapters = [];
            $maxEnd = (int) ($comp['duration_ms'] ?? $asset->getDurationMs());
            foreach ($narration['tracks'] as $idx => $t) {
                if (!is_array($t) || !is_string($t['key'] ?? null)) {
                    continue;
                }
                $step = (int) ($t['step'] ?? ($idx + 1));
                $startMs = max(0, (int) ($t['start_ms'] ?? 0));
                $durMs = max(250, (int) ($t['duration_ms'] ?? 1000));
                $tracks[] = [
                    'part' => (string) ($t['part'] ?? 'step'),
                    'step' => $step,
                    'start_ms' => $startMs,
                    'text' => (string) ($t['text'] ?? ''),
                    'duration_ms' => $durMs,
                    'url' => $this->store->getUrl($t['key'], self::LINK_SECONDS, inside: true),
                ];
                $maxEnd = max($maxEnd, $startMs + $durMs + 300);
            }
            $rawScenes = is_array($comp['scenes'] ?? null) ? $comp['scenes'] : [];
            $cursor = 0;
            foreach ($rawScenes as $idx => $s) {
                if (!is_array($s)) {
                    continue;
                }
                $step = (int) ($s['step'] ?? ($idx + 1));
                $dur = max(500, (int) ($s['duration_ms'] ?? 2000));
                $chapters[] = ['step' => $step, 'start_ms' => $cursor, 'end_ms' => $cursor + $dur];
                $scenesTiming[] = ['step' => $step, 'start' => $cursor, 'duration' => $dur];
                $cursor += $dur;
            }
            $total = max(1000, $cursor ?: $maxEnd, (int) ($narration['word_timings']['total_ms'] ?? 0));

            return [
                'total_ms' => $total,
                'chapters' => $chapters !== [] ? $chapters : $asset->getChapters(),
                'tracks' => $tracks,
                'audio_timing' => ['total_ms' => $total, 'scenes' => $scenesTiming],
                'word_timings' => is_array($narration['word_timings'] ?? null) ? $narration['word_timings'] : null,
            ];
        }

        $rawTracks = [];
        if ($this->voices->current()->isConfigured()) {
            try {
                foreach ($this->scope->within($asset->getWorkspace(), fn(): array => $this->narrations->prepare2d($asset))['tracks'] as $t) {
                    $rawTracks[(int) ($t['step'] ?? 0)] = $t;
                }
            } catch (VoiceUnavailable) {
                // Render without voice-over if provider is unavailable.
            }
        }
        $cursor = 0;
        $chapters = [];
        $tracks = [];
        $scenesTiming = [];
        foreach (is_array($comp['scenes'] ?? null) ? $comp['scenes'] : [] as $idx => $s) {
            if (!is_array($s)) {
                continue;
            }
            $step = (int) ($s['step'] ?? ($idx + 1));
            $planned = max(500, (int) ($s['duration_ms'] ?? 4000));
            $t = $rawTracks[$step] ?? null;
            $voiceDur = $t !== null ? (int) round(((int) $t['duration_ms']) / $tempo) : 0;
            $sceneDur = $t !== null ? max($planned, 300 + $voiceDur + 450) : $planned;
            $chapters[] = ['step' => $step, 'start_ms' => $cursor, 'end_ms' => $cursor + $sceneDur];
            $scenesTiming[] = [
                'step' => $step,
                'start' => $cursor,
                'duration' => $sceneDur,
                'voiceStart' => $cursor + 300,
                'voiceDuration' => $voiceDur,
            ];
            if ($t !== null) {
                $tracks[] = [
                    'part' => $t['part'],
                    'step' => $step,
                    'start_ms' => $cursor + 300,
                    'text' => $t['text'],
                    'duration_ms' => $t['duration_ms'],
                    'url' => $this->store->getUrl($t['key'], self::LINK_SECONDS, inside: true),
                ];
            }
            $cursor += $sceneDur;
        }
        $total = max(1000, $cursor ?: (int) ($comp['duration_ms'] ?? $asset->getDurationMs()));

        return [
            'total_ms' => $total,
            'chapters' => $chapters !== [] ? $chapters : $asset->getChapters(),
            'tracks' => $tracks,
            'audio_timing' => ['total_ms' => $total, 'scenes' => $scenesTiming],
            'word_timings' => is_array($narration['word_timings'] ?? null) ? $narration['word_timings'] : null,
        ];
    }

    /** @return array<string,mixed> */
    private function preview2d(MediaAssetEntity $asset): array
    {
        $version = (int) ($asset->getNarration()['preview']['version'] ?? 0) + 1;
        $comp = is_array($asset->getNarration()['composition'] ?? null) ? $asset->getNarration()['composition'] : [];
        $plan = $this->audioFirst2d($asset);
        $scenes = is_array($plan['audio_timing']['scenes'] ?? null) ? $plan['audio_timing']['scenes'] : [];
        $snapshots = [];
        $customTimes = is_array($comp['preview_times'] ?? null) ? $comp['preview_times'] : [];
        if ($customTimes !== []) {
            $maxS = max(0.5, $plan['total_ms'] / 1000.0);
            foreach (array_slice($customTimes, 0, 24) as $pt) {
                if (is_int($pt) || is_float($pt)) {
                    $snapshots[] = round(max(0.0, min($maxS, (float) $pt)), 3);
                }
            }
        }
        if ($snapshots === [] && $scenes !== []) {
            $count = count($scenes);
            $indices = $count <= 12
                ? range(0, $count - 1)
                : array_values(array_unique(array_map(static fn(int $k): int => (int) round($k * ($count - 1) / 11), range(0, 11))));
            foreach ($indices as $idx) {
                $sc = $scenes[$idx];
                $start = (int) ($sc['start'] ?? 0);
                $dur = max(500, (int) ($sc['duration'] ?? 4000));
                $snapshots[] = round(($start + $dur * 0.55) / 1000, 2);
            }
        }

        $modular = $this->modularScenesPayload($comp);

        $width = max(360, min(1920, (int) ($comp['width'] ?? 1920))) & ~1;
        $height = max(360, min(1920, (int) ($comp['height'] ?? 1080))) & ~1;

        return [
            'id' => (string) $asset->getId(),
            'kind' => 'preview_2d',
            'attempt' => $asset->getAttempts(),
            'prefix' => "p{$version}_",
            'html' => (string) ($comp['html'] ?? ''),
            'scenes_html' => $modular,
            'width' => $width,
            'height' => $height,
            'duration_ms' => $plan['total_ms'],
            'audio_timing' => $plan['audio_timing'],
            'word_timings' => $plan['word_timings'],
            'music_timing' => self::musicTiming($asset),
            'snapshots_s' => $snapshots,
            'logo_url' => $this->logos->workerUrl($asset->getWorkspace(), self::LINK_SECONDS),
            'assets' => $this->sceneAssets($asset),
        ];
    }

    /** @return array<string,mixed> */
    private function render2d(MediaAssetEntity $asset): array
    {
        $comp = is_array($asset->getNarration()['composition'] ?? null) ? $asset->getNarration()['composition'] : [];
        $number = (int) ($asset->getOutput()['montage'] ?? 0) + 1;
        $plan = $this->audioFirst2d($asset);
        $modular = $this->modularScenesPayload($comp);
        $sfx = $this->sfxTimeline($comp, $plan['audio_timing']);

        $hasVideoAsset = array_filter($modular, static fn(array $s): bool => !empty($s['video_asset']) || !empty($s['video_assets'])) !== [];
        $fps = (int) ($comp['fps'] ?? ($modular !== [] ? 60 : 30));
        if ($hasVideoAsset) {
            $fps = min(30, $fps);
        }
        $width = max(360, min(1920, (int) ($comp['width'] ?? 1920))) & ~1;
        $height = max(360, min(1920, (int) ($comp['height'] ?? 1080))) & ~1;
        $motionBlur = (bool) ($comp['motion_blur'] ?? false);
        $subframes = isset($comp['motion_blur_subframes']) && is_int($comp['motion_blur_subframes'])
            ? max(1, min(8, $comp['motion_blur_subframes']))
            : ($motionBlur ? 3 : 1);

        return [
            'id' => (string) $asset->getId(),
            'kind' => 'render_2d',
            'attempt' => $asset->getAttempts(),
            'prefix' => "m{$number}_",
            'html' => (string) ($comp['html'] ?? ''),
            'scenes_html' => $modular,
            'sfx' => $sfx,
            'fps' => $fps,
            'width' => $width,
            'height' => $height,
            'motion_blur' => $motionBlur || $subframes > 1,
            'motion_blur_subframes' => $subframes,
            'end_fade_s' => (float) ($comp['end_fade_s'] ?? 0.0),
            'music_bed' => isset($comp['music_bed']) && is_bool($comp['music_bed']) ? $comp['music_bed'] : null,
            'duration_ms' => $plan['total_ms'],
            'audio_timing' => $plan['audio_timing'],
            'word_timings' => $plan['word_timings'],
            'music_timing' => self::musicTiming($asset),
            'music_track' => $this->musicTrack($asset),
            'logo_url' => $this->logos->workerUrl($asset->getWorkspace(), self::LINK_SECONDS),
            'assets' => $this->sceneAssets($asset),
            'tempo' => Narrations::tempo($asset),
            'captions' => Captions::of($asset)['burned'] ? Captions::forWorker(Captions::of($asset)) : null,
            'chapters' => $plan['chapters'],
            'tracks' => $plan['tracks'],
        ];
    }

    /**
     * Extracts ordered modular scenes (`[{step, html, transition, video_asset}]`) when built via `draft_2d_scene`.
     *
     * @param array<string,mixed> $comp
     * @return list<array{step:int,html:string,transition:string,video_asset:?string,video_assets:list<string>}>
     */
    private function modularScenesPayload(array $comp): array
    {
        $raw = is_array($comp['modular_scenes'] ?? null) ? $comp['modular_scenes'] : [];
        if ($raw === []) {
            return [];
        }
        uksort($raw, static fn(string|int $a, string|int $b): int => (int) $a <=> (int) $b);
        $out = [];
        foreach ($raw as $s) {
            if (!is_array($s) || !is_string($s['html'] ?? null) || $s['html'] === '') {
                continue;
            }
            $videoAsset = is_string($s['video_asset'] ?? null) && $s['video_asset'] !== '' ? $s['video_asset'] : null;
            $videoAssets = is_array($s['video_assets'] ?? null)
                ? array_values(array_filter($s['video_assets'], static fn(mixed $v): bool => is_string($v) && $v !== ''))
                : ($videoAsset !== null ? [$videoAsset] : []);
            $out[] = [
                'step' => (int) ($s['step'] ?? (count($out) + 1)),
                'html' => $s['html'],
                'transition' => is_string($s['transition'] ?? null) ? $s['transition'] : 'wipe_left',
                'video_asset' => $videoAsset,
                'video_assets' => $videoAssets,
            ];
        }

        return $out;
    }

    /**
     * Resolves per-scene SFX (`at_ratio` / `at_s`) into absolute millisecond timestamps aligned to
     * Audio-First scene timing, and automatically adds a subtle transition `whoosh` on non-cut scene changes.
     *
     * @param array<string,mixed> $comp
     * @param array<string,mixed> $audioTiming
     * @return list<array{at_ms:int,kind:string,volume:float}>
     */
    private function sfxTimeline(array $comp, array $audioTiming): array
    {
        $raw = is_array($comp['modular_scenes'] ?? null) ? $comp['modular_scenes'] : [];
        if ($raw === []) {
            return [];
        }
        uksort($raw, static fn(string|int $a, string|int $b): int => (int) $a <=> (int) $b);
        $timingByStep = [];
        foreach (is_array($audioTiming['scenes'] ?? null) ? $audioTiming['scenes'] : [] as $t) {
            if (is_array($t) && isset($t['step'])) {
                $timingByStep[(int) $t['step']] = $t;
            }
        }
        $events = [];
        $idx = 0;
        foreach ($raw as $s) {
            if (!is_array($s)) {
                continue;
            }
            $step = (int) ($s['step'] ?? ($idx + 1));
            $t = $timingByStep[$step] ?? null;
            $startMs = (int) ($t['start'] ?? 0);
            $durMs = max(1000, (int) ($t['duration'] ?? ($s['duration_ms'] ?? 4000)));
            $transition = is_string($s['transition'] ?? null) ? $s['transition'] : 'wipe_left';
            $hasTransitionSfx = false;

            foreach (is_array($s['sfx'] ?? null) ? $s['sfx'] : [] as $item) {
                if (!is_array($item) || !is_string($item['kind'] ?? null)) {
                    continue;
                }
                $offsetMs = isset($item['at_ratio']) && (is_int($item['at_ratio']) || is_float($item['at_ratio']))
                    ? (int) round($durMs * max(0.0, min(0.98, (float) $item['at_ratio'])))
                    : (int) round(max(0.0, (float) ($item['at_s'] ?? 0)) * 1000);
                $offsetMs = min($offsetMs, max(0, $durMs - 100));
                if ($offsetMs <= 300 && in_array($item['kind'], ['whoosh', 'swoosh'], true)) {
                    $hasTransitionSfx = true;
                }
                $events[] = [
                    'at_ms' => $startMs + $offsetMs,
                    'kind' => $item['kind'],
                    'volume' => isset($item['volume']) && (is_int($item['volume']) || is_float($item['volume'])) ? (float) $item['volume'] : 0.36,
                ];
            }
            if ($idx > 0 && $transition !== 'cut' && !$hasTransitionSfx) {
                $events[] = ['at_ms' => max(0, $startMs - 40), 'kind' => 'whoosh', 'volume' => 0.26];
            }
            $idx++;
        }
        usort($events, static fn(array $a, array $b): int => $a['at_ms'] <=> $b['at_ms']);

        return array_slice($events, 0, 40);
    }

    /** @return array<string,mixed>|null */
    private static function musicTiming(MediaAssetEntity $asset): ?array
    {
        $m = $asset->getNarration()['music'] ?? null;
        if (!is_array($m) || !is_string($m['key'] ?? null)) {
            return null;
        }
        $bpm = (float) ($m['bpm'] ?? 120.0);

        return [
            'bpm' => $bpm,
            'beat_s' => (float) ($m['beat_s'] ?? round(60.0 / max(60.0, $bpm), 4)),
            'sixteenth_s' => (float) ($m['sixteenth_s'] ?? round(15.0 / max(60.0, $bpm), 4)),
            'drop_s' => (float) ($m['drop_s'] ?? 0.0),
            'target_drop_s' => isset($m['target_drop_s']) && (is_int($m['target_drop_s']) || is_float($m['target_drop_s'])) ? (float) $m['target_drop_s'] : null,
            'offset_s' => (float) ($m['offset_s'] ?? 0.0),
            'duration_s' => (float) ($m['duration_s'] ?? 30.0),
        ];
    }

    /** @return array<string,mixed>|null */
    private function musicTrack(MediaAssetEntity $asset): ?array
    {
        $m = $asset->getNarration()['music'] ?? null;
        if (!is_array($m) || !is_string($m['key'] ?? null) || $m['key'] === '') {
            return null;
        }

        return [
            'url' => $this->store->getUrl($m['key'], self::LINK_SECONDS, inside: true),
            'offset_s' => (float) ($m['offset_s'] ?? 0.0),
            'bpm' => (float) ($m['bpm'] ?? 120.0),
            'drop_s' => (float) ($m['drop_s'] ?? 0.0),
            'target_drop_s' => isset($m['target_drop_s']) && (is_int($m['target_drop_s']) || is_float($m['target_drop_s'])) ? (float) $m['target_drop_s'] : null,
            'duration_s' => (float) ($m['duration_s'] ?? 30.0),
        ];
    }

    /**
     * Signed internal MinIO URLs for AI-generated scene visuals (`assets/<name>.png`) so media-worker
     * downloads them locally before running Chromium completely offline.
     *
     * @return list<array{name:string,url:string}>
     */
    private function sceneAssets(MediaAssetEntity $asset): array
    {
        $raw = is_array($asset->getNarration()['assets'] ?? null) ? $asset->getNarration()['assets'] : [];
        $out = [];
        foreach ($raw as $name => $meta) {
            if (!is_string($name) || !is_array($meta) || !is_string($meta['key'] ?? null)) {
                continue;
            }
            $out[] = [
                'name' => $name,
                'url' => $this->store->getUrl($meta['key'], self::LINK_SECONDS, inside: true),
            ];
        }

        return $out;
    }

    /**
     * The preview of a retouch (23/11): the title screen as the montage will
     * draw it, and the image of a step with a sentence of its subtitles in the
     * chosen style, both from the filmed video.
     *
     * @return array<string,mixed>
     */
    private function previewing(MediaAssetEntity $asset): array
    {
        $version = (int) ($asset->getNarration()['preview']['version'] ?? 0) + 1;
        $said = array_values(array_filter($this->narrations->parts($asset), static fn(array $p): bool => $p[0] === 'step'));
        $shown = $said[0] ?? null;
        $kept = Narrations::kept($asset, $this->filmed($asset));
        $chapter = null;
        foreach ($kept as $c) {
            if ($shown === null || $c['step'] === $shown[1]) {
                $chapter = $c;
                break;
            }
        }
        $sentence = $shown === null ? 'Les sous-titres de la voix off.' : ((preg_split('/(?<=[.!?…])\s+/u', $shown[2]) ?: [$shown[2]])[0]);

        return [
            'id' => (string) $asset->getId(),
            'kind' => 'preview',
            'attempt' => $asset->getAttempts(),
            'prefix' => "p{$version}_",
            'source_url' => $this->store->getUrl($asset->sourceKey(), self::LINK_SECONDS, inside: true),
            'size' => $asset->getSize(),
            'sha256' => $asset->getSha256(),
            'title' => $this->playback->tutorialTitle($asset),
            'logo_url' => $this->logos->workerUrl($asset->getWorkspace(), self::LINK_SECONDS),
            'brand' => self::brand($asset),
            'duration_ms' => $asset->getDurationMs(),
            'chapters' => $kept,
            'visual_effects' => VisualEffects::forWorker($asset, $kept),
            'openscreen_framed' => $this->store->size($asset->cursorKey()) !== null
                || !empty($asset->getNarration()['video_vision']['openscreen_cursor'])
                || !empty($asset->getNarration()['openscreen']),
            'frame_ms' => $chapter === null ? 0 : ($chapter['click_ms'] ?? $chapter['start_ms']),
            'sample' => $sentence,
            'captions' => Captions::forWorker(Captions::of($asset)),
        ];
    }

    private function telemetryUrl(MediaAssetEntity $asset): ?string
    {
        $file = $asset->getSteps()['_telemetry']['file'] ?? null;
        if (!is_string($file) || $file === '') {
            return null;
        }

        return $this->store->getUrl($asset->prefix() . 'hls/' . $file, self::LINK_SECONDS, inside: true);
    }

    /**
     * A request gets a short title from Claude once, from what was asked, for
     * its title screen and its guide: never the title of its conversation,
     * which a greeting can give (essai du 23/11).
     */
    private function entitle(MediaAssetEntity $asset): void
    {
        $request = $asset->getTrainingRequest();
        if ($request->getTitle() === null) {
            // The worker works for every company: the one of the video pays its title (crédit unifié).
            $request->entitle($this->scope->within($asset->getWorkspace(), fn(): ?string => $this->titles->ofTutorial($request->getPrompt())));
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

        return $asset->getStatus() === MediaAssetEntity::PROCESSING || $mounting || self::isRendering($asset) || self::isPreviewing($asset) ? $asset : null;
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
        if (self::isPreviewing($asset)) {
            $this->completePreview($asset, $made);

            return;
        }
        if (self::isRendering($asset)) {
            $this->completeRender($asset, $made);

            return;
        }
        $key = base64_decode((string) ($made['key'] ?? ''), true);
        if ($key === false || strlen($key) !== 16) {
            throw new InvalidArgumentException('The key of the segments is 16 bytes, in base64.');
        }
        $output = $this->output($asset, $made);
        $duration = is_int($made['duration_ms'] ?? null) && $made['duration_ms'] > 0 ? $made['duration_ms'] : $asset->getDurationMs();
        $encrypted = $this->encrypter->encrypt($key, self::keyContext($asset));

        // A film of the studio is prepared from its MP4, which the studio also left as the file to download.
        if ($asset->isFilm() && $output['mp4'] === null && $this->store->size($asset->prefix() . 'hls/' . FilmJobs::DOWNLOAD) !== null) {
            $output['mp4'] = FilmJobs::DOWNLOAD;
        }
        if ($asset->is2d()) {
            $this->complete2d($asset, $made, $output, $encrypted, $duration);

            return;
        }
        if (self::isSplicing($asset)) {
            $this->completeSplice($asset, $made, $output, $encrypted, $duration);

            return;
        }
        if ($asset->getStatus() === MediaAssetEntity::READY) {
            $this->completeMontage($asset, $made, $output, $encrypted, $duration);

            return;
        }
        if (
            is_int($made['rendered_size'] ?? null)
            && $made['rendered_size'] > 0
            && is_string($made['rendered_sha256'] ?? null)
            && preg_match('/\A[0-9a-f]{64}\z/i', $made['rendered_sha256']) === 1
        ) {
            $asset->replaceSource($made['rendered_size'], $made['rendered_sha256']);
        }
        if (is_array($made['openscreen'] ?? null)) {
            $os = $made['openscreen'];
            $output['openscreen'] = array_filter([
                'backend' => is_string($os['backend'] ?? null) ? $os['backend'] : null,
                'auto_zooms' => is_int($os['auto_zooms'] ?? null) ? $os['auto_zooms'] : null,
                'render_fps' => is_numeric($os['render_fps'] ?? null) ? round((float) $os['render_fps'], 2) : null,
                'wall_s' => is_numeric($os['wall_s'] ?? null) ? round((float) $os['wall_s'], 2) : null,
            ], static fn(mixed $v): bool => $v !== null);
        }
        $asset->ready($output, $encrypted, $duration);
        $existingSim = $asset->getSimulationManifest();
        if (!is_array($existingSim) || ($existingSim['source'] ?? null) !== 'cloud') {
            $this->simulationBuilder?->buildForAsset($asset);
        }
        $this->entitle($asset);
        // The voice-over comes next, when one is set: what nobody wrote, the fast model writes (essai du 11/11).
        $audioMode = Narrations::audioMode($asset);
        $keepOriginalOnly = $audioMode === Narrations::AUDIO_KEEP_ORIGINAL;
        if (!$keepOriginalOnly && $this->voices->current()->isConfigured()) {
            $this->scope->within($asset->getWorkspace(), fn() => $this->texts->complete($asset));
        }
        $hasEffects = VisualEffects::of($asset)['effects'] !== [];
        if (
            (!$keepOriginalOnly && $this->voices->current()->isConfigured() && $this->narrations->parts($asset) !== [])
            || ($asset->isIngested() && $hasEffects)
        ) {
            $asset->queueMontage();
        }
        // The staged guide next, after the montage when there is one.
        $asset->queueRender();
        $this->em->flush();
        $voiceComing = $asset->getMontage() === MediaAssetEntity::MONTAGE_PENDING;
        $this->notes->videoReady($asset->getTrainingRequest(), $voiceComing);
        if (!$voiceComing) {
            $this->postProd?->proposeIfUseful($asset);
        }
    }

    /**
     * Completes a `splice_chapters` job (Lot 8, PR 2): keeps the candidate isolated as
     * `pending_validation`, updates its recalculated chapters and spliced master fingerprint,
     * queues voice-over montage (reusing cached untouched tracks) + guide render, and flips
     * the linked `TutorialReplayEntity` to `ready_for_validation`.
     *
     * @param array<string,mixed> $made
     * @param array<string,mixed> $output
     */
    private function completeSplice(MediaAssetEntity $asset, array $made, array $output, string $encrypted, int $duration): void
    {
        $steps = count($asset->getScenario()?->getScenario()['etapes'] ?? []);
        $chapters = MediaAssets::chapters($made['chapters'] ?? null, $duration, $steps);
        $mergedSize = is_int($made['merged_size'] ?? null) && $made['merged_size'] > 0 ? $made['merged_size'] : null;
        $mergedSha = is_string($made['merged_sha256'] ?? null) ? $made['merged_sha256'] : null;

        $narration = $asset->getNarration() ?? [];
        $splice = is_array($narration['splice'] ?? null) ? $narration['splice'] : [];
        unset($narration['splice']);
        $narration['spliced_from'] = $splice;
        $narration['filmed'] = $chapters;
        $asset->narrate($narration);

        $asset->spliced($output, $encrypted, $duration, $chapters, $mergedSize, $mergedSha);
        $this->simulationBuilder?->buildForAsset($asset);
        $this->entitle($asset);

        if ($this->voices->current()->isConfigured()) {
            $this->scope->within($asset->getWorkspace(), fn() => $this->texts->complete($asset));
        }
        if ($this->voices->current()->isConfigured() && $this->narrations->parts($asset) !== []) {
            $asset->queueMontage();
        }
        $asset->queueRender();

        $replayId = is_string($splice['replay_id'] ?? null) ? $splice['replay_id'] : '';
        $replay = preg_match('/\A[0-9a-f-]{36}\z/i', $replayId) === 1
            ? $this->em->find(TutorialReplayEntity::class, new Id($replayId))
            : null;
        if ($replay instanceof TutorialReplayEntity && $replay->isActive()) {
            $replay->markReadyForValidation();
        }

        $this->em->flush();
        $this->notes->replayReadyForValidation($asset->getTrainingRequest(), $replay?->getChangedSteps() ?? []);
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
        $openscreenMeta = is_array($asset->getOutput()['openscreen'] ?? null) ? ['openscreen' => $asset->getOutput()['openscreen']] : [];
        // Subtitles burned into this montage: the player draws none of its own.
        $asset->remount(['montage' => $number, 'burned' => Captions::of($asset)['burned']] + $openscreenMeta + $output, $encrypted, $duration, $chapters);
        $asset->queueRender();
        $this->em->flush();
        $this->notes->montageReady($asset->getTrainingRequest());
        if ($number === 1 && !$asset->is2d()) {
            $this->postProd?->proposeIfUseful($asset);
        }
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
            'mp4' => $file($made['mp4'] ?? null),
            'thumbnails' => $images($made['thumbnails'] ?? null),
            'guide' => $images($made['guide'] ?? null),
        ];
    }

    /**
     * What the rendering made: only names of this rendering, in the storage. The guide of the platform stays until
     * the new one is complete.
     *
     * @param array<string,mixed> $made untrusted
     */
    private function completeRender(MediaAssetEntity $asset, array $made): void
    {
        $version = (int) ($asset->getPresentation()['version'] ?? 0) + 1;
        $prefix = "r{$version}_";
        $documents = ['steps_png' => [], 'clips_mp4' => []];
        foreach (is_array($made['files'] ?? null) ? $made['files'] : [] as $name) {
            if (!is_string($name) || preg_match(self::FILE_NAME, $name) !== 1 || !str_starts_with($name, $prefix)) {
                throw new InvalidArgumentException('A rendered file is named by its rendering.');
            }
            if ($this->store->size($asset->prefix() . 'hls/' . $name) === null) {
                throw new InvalidArgumentException("The file {$name} is not in the storage.");
            }
            $rest = substr($name, strlen($prefix));
            if ($rest === 'guide.pdf' || $rest === 'slides.pdf') {
                $documents[str_replace('.', '_', $rest)] = $name;
            } elseif (preg_match('/\Astep_(\d+)\.png\z/', $rest, $m) === 1) {
                $documents['steps_png'][$m[1]] = $name;
            } elseif (preg_match('/\Aclip_(\d+)\.mp4\z/', $rest, $m) === 1) {
                $documents['clips_mp4'][$m[1]] = $name;
            }
        }
        if (!isset($documents['guide_pdf'])) {
            throw new InvalidArgumentException('A rendering makes at least the guide.');
        }
        $asset->rendered($version, $documents);
        $this->em->flush();
    }

    /**
     * Completes a 2D HyperFrames lesson render (first render or re-render after edits).
     *
     * @param array<string,mixed> $made
     * @param array<string,mixed> $output
     */
    private function complete2d(MediaAssetEntity $asset, array $made, array $output, string $encrypted, int $duration): void
    {
        $placements = [];
        foreach (is_array($made['placements'] ?? null) ? $made['placements'] : [] as $p) {
            if (!is_array($p)) {
                continue;
            }
            $part = $p['part'] ?? 'step';
            $start = $p['start_ms'] ?? null;
            $length = $p['duration_ms'] ?? null;
            $step = $p['step'] ?? null;
            if (is_string($part) && is_int($start) && is_int($length) && $start >= 0 && $length > 0) {
                $placements[] = ['part' => $part, 'step' => is_int($step) ? $step : null, 'start_ms' => $start, 'duration_ms' => $length];
            }
        }
        $narration = $asset->getNarration() ?? [];
        if (is_array($made['render_qa'] ?? null)) {
            $narration['render_qa'] = $made['render_qa'];
        }
        $asset->narrate(['placements' => $placements] + $narration);
        $sceneCount = count(is_array($narration['composition']['scenes'] ?? null) ? $narration['composition']['scenes'] : []);
        $chapters = isset($made['chapters'])
            ? MediaAssets::chapters($made['chapters'], $duration, max($sceneCount, count($asset->getChapters())))
            : $asset->getChapters();
        $wasReady = $asset->getStatus() === MediaAssetEntity::READY;
        $number = (int) ($asset->getOutput()['montage'] ?? 0) + 1;
        $meta = ['montage' => $number, 'burned' => Captions::of($asset)['burned']] + $output;
        if ($wasReady) {
            $asset->remount($meta, $encrypted, $duration, $chapters);
            $this->em->flush();
            $this->notes->montageReady($asset->getTrainingRequest());
        } else {
            $asset->ready($meta, $encrypted, $duration);
            $asset->remount($meta, $encrypted, $duration, $chapters);
            $this->em->flush();
            $this->notes->videoReady($asset->getTrainingRequest(), false);
        }
    }

    /**
     * What the preview made: its images, named by it, in the storage.
     *
     * @param array<string,mixed> $made untrusted
     */
    private function completePreview(MediaAssetEntity $asset, array $made): void
    {
        $version = (int) ($asset->getNarration()['preview']['version'] ?? 0) + 1;
        $images = [];
        $frames = [];
        foreach (is_array($made['files'] ?? null) ? $made['files'] : [] as $name) {
            if (!is_string($name) || $this->store->size($asset->prefix() . 'hls/' . $name) === null) {
                throw new InvalidArgumentException('A preview is named by its version, and is in the storage.');
            }
            if (preg_match('/\Ap' . $version . '_(title|caption)\.png\z/', $name, $m) === 1) {
                $images[$m[1]] = $name;
            } elseif (preg_match('/\Ap' . $version . '_frame_(\d+)\.png\z/', $name, $m) === 1) {
                $frames[(int) $m[1]] = $name;
            } else {
                throw new InvalidArgumentException('A preview is named by its version, and is in the storage.');
            }
        }
        if ($frames !== []) {
            ksort($frames);
            $images['frames'] = array_values($frames);
        } elseif (!isset($images['caption'])) {
            throw new InvalidArgumentException('A preview shows the subtitles or 2D frames at least.');
        }
        $qa = is_array($made['qa'] ?? null) ? $made['qa'] : null;
        $asset->retouched($version, $images, $qa);
        $this->em->flush();
    }

    /** A try that failed: another one later, or the end after the last. */
    public function fail(MediaAssetEntity $asset, string $reason): void
    {
        if (self::isPreviewing($asset)) {
            // A preview tries twice at most: the creator is waiting, and can retouch again.
            if ($asset->getAttempts() >= 2) {
                $asset->retouchFailed();
                $this->em->flush();

                return;
            }
            $this->em->getConnection()->executeStatement(
                'UPDATE media_asset SET updated_at = ? WHERE id = ?',
                ['2000-01-01 00:00:00', $asset->getId()->getValue()->getBytes()],
            );

            return;
        }
        if (self::isRendering($asset)) {
            // After its last try, the rendering gives up: the guide stays as the platform draws it.
            if ($asset->getAttempts() >= self::MAX_ATTEMPTS) {
                $asset->renderFailed();
                $this->em->flush();

                return;
            }
            $this->em->getConnection()->executeStatement(
                'UPDATE media_asset SET updated_at = ? WHERE id = ?',
                ['2000-01-01 00:00:00', $asset->getId()->getValue()->getBytes()],
            );

            return;
        }
        if ($asset->getStatus() === MediaAssetEntity::READY && $asset->getAttempts() >= self::MAX_ATTEMPTS) {
            // The montage gives up; the video stays playable, as it was filmed.
            $asset->montageFailed();
            $this->em->flush();
            $this->notes->montageFailed($asset->getTrainingRequest(), $reason);

            return;
        }
        if ($asset->getAttempts() >= self::MAX_ATTEMPTS) {
            $this->syncReplayFailed($asset, $reason);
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
                . ' OR (a.status = :ready AND (a.montage = :pending OR a.render = :pending OR a.retouch = :pending) AND a.attempts >= :max AND a.updatedAt < :stale)')
            ->setParameter('processing', MediaAssetEntity::PROCESSING)
            ->setParameter('ready', MediaAssetEntity::READY)
            ->setParameter('pending', MediaAssetEntity::MONTAGE_PENDING)
            ->setParameter('uploading', MediaAssetEntity::UPLOADING)
            ->setParameter('max', self::MAX_ATTEMPTS)
            ->setParameter('stale', $stale)
            ->setParameter('abandoned', $abandoned)
            ->getQuery()->getResult();
        foreach ($assets as $asset) {
            if (self::isPreviewing($asset)) {
                $asset->retouchFailed(); // What waits behind it gets its own tries.
                $retired++;
                continue;
            }
            if ($asset->getStatus() === MediaAssetEntity::READY && $asset->getMontage() !== MediaAssetEntity::MONTAGE_PENDING) {
                $asset->renderFailed(); // The guide stays as the platform draws it.
                $retired++;
                continue;
            }
            if ($asset->getStatus() === MediaAssetEntity::READY) {
                $asset->montageFailed();
                $this->notes->montageFailed($asset->getTrainingRequest(), "le montage n'a pas abouti");
                $retired++;
                continue;
            }
            $reason = $asset->getStatus() === MediaAssetEntity::UPLOADING
                ? "La vidéo n'est jamais arrivée du poste."
                : "La préparation de la vidéo n'a pas abouti.";
            $this->syncReplayFailed($asset, $reason);
            $this->media->fail($asset, $reason);
            $this->notes->videoFailed($asset->getTrainingRequest(), $reason);
            $retired++;
        }
        $this->em->flush();

        return $retired;
    }

    /** Marks any linked active replay as failed when its candidate asset permanently fails. */
    private function syncReplayFailed(MediaAssetEntity $asset, string $reason): void
    {
        $splice = $asset->getNarration()['splice'] ?? $asset->getNarration()['spliced_from'] ?? null;
        $replayId = is_array($splice) && is_string($splice['replay_id'] ?? null) ? $splice['replay_id'] : '';
        if (preg_match('/\A[0-9a-f-]{36}\z/i', $replayId) !== 1) {
            return;
        }
        $replay = $this->em->find(TutorialReplayEntity::class, new Id($replayId));
        if ($replay instanceof TutorialReplayEntity && $replay->isActive()) {
            $replay->fail($reason);
        }
    }

    public static function keyContext(MediaAssetEntity $asset): string
    {
        return 'media_key:' . $asset->getId();
    }
}
