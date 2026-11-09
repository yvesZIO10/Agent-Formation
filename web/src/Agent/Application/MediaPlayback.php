<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Infrastructure\MediaStore;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Infrastructure\Crypto\EncrypterInterface;

/**
 * What the player of a video reads: its chapters (the steps of the filmed
 * version), the HLS playlists rewritten with segment links signed for a few
 * minutes, the key of the segments, and the subtitles (the comment of each
 * step, until the voice-over of lot 5).
 */
class MediaPlayback
{
    /** A segment link lives five minutes: the player asks for a new playlist after. */
    public const LINK_SECONDS = 300;

    private const CLICKS = ['left_click' => 'Clic sur', 'double_click' => 'Double-clic sur', 'triple_click' => 'Triple-clic sur', 'right_click' => 'Clic droit sur'];

    public function __construct(
        private EntityManagerInterface $em,
        private MediaStore $store,
        private EncrypterInterface $encrypter,
    ) {
    }

    /** The latest video of a request, whatever its state. */
    public function ofRequest(TrainingRequestEntity $request): ?MediaAssetEntity
    {
        return $this->em->getRepository(MediaAssetEntity::class)->findOneBy(['trainingRequest' => $request], ['createdAt' => 'DESC']);
    }

    /** @return array<string,mixed> */
    public function view(MediaAssetEntity $asset, string $base): array
    {
        $ready = $asset->getStatus() === MediaAssetEntity::READY;
        $output = $asset->getOutput();
        $image = fn(mixed $name): ?string => $ready && is_string($name) ? $this->store->getUrl($asset->prefix() . 'hls/' . $name, self::LINK_SECONDS) : null;

        return [
            'id' => (string) $asset->getId(),
            'status' => $asset->getStatus(),
            'duration_ms' => $asset->getDurationMs(),
            'failure_reason' => $asset->getFailureReason(),
            'poster_url' => $image($output['poster'] ?? null),
            'master_url' => $ready ? "{$base}/hls/master" : null,
            'subtitles_url' => $ready ? "{$base}/subtitles" : null,
            'chapters' => array_map(fn(array $c): array => $c + [
                'thumbnail_url' => $image($output['thumbnails'][(string) $c['step']] ?? null),
            ], $this->chapters($asset)),
        ];
    }

    /**
     * The chapters with what the tutorial says: the gesture of the step in
     * plain words, and its comment as text.
     *
     * @return list<array{step:int,start_ms:int,end_ms:int,title:string,comment:string}>
     */
    public function chapters(MediaAssetEntity $asset): array
    {
        $steps = $asset->getScenario()?->getScenario()['etapes'] ?? [];

        return array_map(static function (array $c) use ($steps): array {
            $step = is_array($steps[$c['step'] - 1] ?? null) ? $steps[$c['step'] - 1] : [];

            return $c + ['title' => self::title($c['step'], $step), 'comment' => self::plain((string) ($step['commentaire'] ?? ''))];
        }, $asset->getChapters());
    }

    public function master(MediaAssetEntity $asset): string
    {
        $lines = ['#EXTM3U', '#EXT-X-VERSION:3'];
        foreach ($asset->getOutput()['renditions'] ?? [] as $r) {
            $resolution = $r['width'] > 0 ? ",RESOLUTION={$r['width']}x{$r['height']}" : '';
            $lines[] = '#EXT-X-STREAM-INF:BANDWIDTH=' . max(1, (int) $r['bandwidth']) . $resolution;
            $lines[] = basename((string) $r['playlist'], '.m3u8');
        }

        return implode("\n", $lines) . "\n";
    }

    /** A rendition's playlist, its segments signed, its key served by the platform. Null for an unknown one. */
    public function rendition(MediaAssetEntity $asset, string $name, string $keyUrl): ?string
    {
        $known = array_column($asset->getOutput()['renditions'] ?? [], 'playlist');
        if (!in_array("{$name}.m3u8", $known, true)) {
            return null;
        }
        $lines = [];
        foreach (preg_split('/\R/', $this->store->read($asset->prefix() . "hls/{$name}.m3u8")) ?: [] as $line) {
            $line = trim($line);
            if (str_starts_with($line, '#EXT-X-KEY')) {
                $line = (string) preg_replace('/URI="[^"]*"/', 'URI="' . $keyUrl . '"', $line);
            } elseif ($line !== '' && !str_starts_with($line, '#')) {
                // Only the segments of this video, by name: nothing in a playlist points elsewhere.
                if (preg_match(MediaJobs::FILE_NAME, $line) !== 1) {
                    continue;
                }
                $line = $this->store->getUrl($asset->prefix() . 'hls/' . $line, self::LINK_SECONDS);
            }
            $lines[] = $line;
        }

        return implode("\n", $lines) . "\n";
    }

    /** The 16 bytes that open the segments. */
    public function key(MediaAssetEntity $asset): string
    {
        return $this->encrypter->decrypt((string) $asset->getHlsKey(), MediaJobs::keyContext($asset));
    }

    /** WebVTT: one cue per chapter, the comment of the step, or the step itself without one. */
    public function subtitles(MediaAssetEntity $asset): string
    {
        $cues = ['WEBVTT', ''];
        foreach ($this->chapters($asset) as $c) {
            $text = $c['comment'] !== '' ? $c['comment'] : $c['title'];
            if ($c['end_ms'] <= $c['start_ms']) {
                continue;
            }
            // A cue never holds "-->" nor an empty line: it would end early or break the file.
            $text = trim((string) preg_replace("/\n{2,}/", "\n", str_replace('-->', '→', $text)));
            $cues[] = (string) $c['step'];
            $cues[] = self::time($c['start_ms']) . ' --> ' . self::time($c['end_ms']);
            $cues[] = $text;
            $cues[] = '';
        }

        return implode("\n", $cues);
    }

    /** The gesture of a step in the words of the canvas: « Clic sur « Nouvelle facture » ». */
    public static function title(int $number, array $step): string
    {
        $target = (string) ($step['cible'] ?? '');
        $value = (string) ($step['valeur'] ?? '');
        $said = match ($step['action'] ?? '') {
            'type' => "Saisir « {$value} » dans « {$target} »",
            'key' => $target === '' || $target === 'Clavier' ? "Touche « {$value} »" : "Touche « {$value} » sur « {$target} »",
            default => (self::CLICKS[$step['action'] ?? ''] ?? self::CLICKS['left_click']) . " « {$target} »",
        };

        return "Étape {$number} · {$said}";
    }

    /** Markdown as plain text: what a subtitle can show. */
    public static function plain(string $markdown): string
    {
        $text = (string) preg_replace('/!\[[^\]]*\]\([^)]*\)/', '', $markdown);
        $text = (string) preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', $text);
        $text = (string) preg_replace('/^\s{0,3}(#{1,6}\s+|>\s?|[-*+]\s+(\[[ xX]\]\s+)?|\d+\.\s+)/m', '', $text);
        $text = (string) preg_replace('/(\*\*|__|\*|_|~~|`)(.+?)\1/', '$2', $text);
        $text = str_replace(['`', '<', '>'], ['', '‹', '›'], $text);

        return trim((string) preg_replace("/[ \t]+/", ' ', $text));
    }

    private static function time(int $ms): string
    {
        return sprintf('%02d:%02d:%02d.%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }
}
