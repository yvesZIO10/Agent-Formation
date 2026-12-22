<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Infrastructure\MediaStore;
use Ai\Application\Voice\Voices;
use Ai\Application\Voice\VoiceUnavailable;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The voice-over of a video, read from the filmed version: the introduction,
 * the comment of each step, the conclusion. One WAV track each, kept in the
 * bucket under the video; a track whose text and voice did not change is
 * not asked again, so a correction pays only for what it changes.
 *
 * The corrections asked in plain words (lot 5, E) are kept with the video,
 * in `narration.edits`: a text said in place of the filmed one (`texts`, by
 * `introduction`, `step:N` or `conclusion`; empty: nothing said), the voice
 * (`voice`), and a pause after a step (`pauses`, ms by step). Since the
 * retouches of 23/11: the pace of the voice (`tempo`, 0.75 to 1.5), the
 * steps taken out of the video (`removed`), and the style of the subtitles
 * (`captions`, see Captions).
 */
class Narrations
{
    public const AUDIO_REPLACE = 'replace_with_voiceover';
    public const AUDIO_DUCK = 'duck_original_under_voiceover';
    public const AUDIO_KEEP_ORIGINAL = 'keep_original_only';
    public const AUDIO_MODES = [self::AUDIO_DUCK, self::AUDIO_KEEP_ORIGINAL, self::AUDIO_REPLACE];

    public function __construct(
        private EntityManagerInterface $em,
        private MediaStore $store,
        private Voices $voices,
    ) {
    }

    /**
     * The tracks of the video with the provider in use, made where missing.
     * Each new track keeps its length in characters and its cost (null when
     * the provider's plan is what is paid); `spent_micro_usd` adds up what
     * the voice of this video has cost, montage after montage (C12).
     *
     * @return array{provider:string,voice:string,spent_micro_usd:int,tracks:list<array{part:string,step:?int,text:string,key:string,duration_ms:int,hash:string,chars?:int,cost_micro_usd?:?int}>}
     * @throws VoiceUnavailable
     */
    public function prepare(MediaAssetEntity $asset): array
    {
        $provider = $this->voices->current();
        if (!$provider->isConfigured()) {
            throw new VoiceUnavailable('Aucune voix off n\'est réglée dans l\'administration.');
        }
        $chosen = $asset->getNarration()['edits']['voice'] ?? null;
        $voice = in_array($chosen, array_column($provider->voices(), 'id'), true) ? (string) $chosen : $provider->defaultVoice();
        $spent = (int) ($asset->getNarration()['spent_micro_usd'] ?? 0);
        $known = [];
        foreach ($asset->getNarration()['tracks'] ?? [] as $track) {
            $known[$track['hash']] = $track;
        }

        $tracks = [];
        foreach ($this->parts($asset) as [$part, $step, $text]) {
            $hash = hash('sha256', $provider->key() . "\0" . $voice . "\0" . $text);
            if (isset($known[$hash])) {
                $tracks[] = ['part' => $part, 'step' => $step] + $known[$hash];
                continue;
            }
            $speech = $provider->synthesize($text, $voice);
            $key = $asset->prefix() . 'voice/' . substr($hash, 0, 32) . '.wav';
            $this->store->put($key, $speech->wav, 'audio/wav');
            $cost = $provider->costMicroUsd($text, $speech);
            $spent += $cost ?? 0;
            $tracks[] = [
                'part' => $part, 'step' => $step, 'text' => $text, 'key' => $key, 'duration_ms' => $speech->durationMs, 'hash' => $hash,
                'chars' => mb_strlen($text), 'cost_micro_usd' => $cost,
            ];
        }

        $narration = ['provider' => $provider->key(), 'voice' => $voice, 'spent_micro_usd' => $spent, 'tracks' => $tracks];
        // The filmed chapters, corrections, music and video_vision metadata stay across every montage.
        $asset->narrate($narration + array_intersect_key($asset->getNarration() ?? [], [
            'filmed' => true,
            'edits' => true,
            'composition' => true,
            'preview' => true,
            'music' => true,
            'video_vision' => true,
            'postprod_director_ran' => true,
        ]));
        $this->em->flush();

        return $narration;
    }

    /**
     * Synthesizes voice tracks for a 2D HyperFrames lesson (PR 3), reusing the SHA-256 cache.
     *
     * @return array{provider:string,voice:string,spent_micro_usd:int,tracks:list<array{part:string,step:?int,start_ms:int,text:string,key:string,duration_ms:int,hash:string,chars?:int,cost_micro_usd?:?int}>}
     * @throws VoiceUnavailable
     */
    public function prepare2d(MediaAssetEntity $asset): array
    {
        $provider = $this->voices->current();
        if (!$provider->isConfigured()) {
            throw new VoiceUnavailable('Aucune voix off n\'est réglée dans l\'administration.');
        }
        $chosen = $asset->getNarration()['edits']['voice'] ?? null;
        $voice = in_array($chosen, array_column($provider->voices(), 'id'), true) ? (string) $chosen : $provider->defaultVoice();
        $spent = (int) ($asset->getNarration()['spent_micro_usd'] ?? 0);
        $known = [];
        foreach ($asset->getNarration()['tracks'] ?? [] as $track) {
            if (is_array($track) && isset($track['hash'])) {
                $known[$track['hash']] = $track;
            }
        }
        $tracks = [];
        foreach ($asset->getNarration()['composition']['scenes'] ?? [] as $scene) {
            if (!is_array($scene)) {
                continue;
            }
            $step = (int) ($scene['step'] ?? 0);
            $text = self::said($asset, "step:{$step}", (string) ($scene['voice_text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $startMs = max(0, (int) ($scene['start_ms'] ?? 0));
            $hash = hash('sha256', $provider->key() . "\0" . $voice . "\0" . $text);
            if (isset($known[$hash])) {
                $tracks[] = ['part' => 'step', 'step' => $step, 'start_ms' => $startMs] + $known[$hash];
                continue;
            }
            $speech = $provider->synthesize($text, $voice);
            $key = $asset->prefix() . 'voice/' . substr($hash, 0, 32) . '.wav';
            $this->store->put($key, $speech->wav, 'audio/wav');
            $cost = $provider->costMicroUsd($text, $speech);
            $spent += $cost ?? 0;
            $tracks[] = [
                'part' => 'step', 'step' => $step, 'start_ms' => $startMs, 'text' => $text, 'key' => $key,
                'duration_ms' => $speech->durationMs, 'hash' => $hash, 'chars' => mb_strlen($text), 'cost_micro_usd' => $cost,
            ];
        }
        $narration = ['provider' => $provider->key(), 'voice' => $voice, 'spent_micro_usd' => $spent, 'tracks' => $tracks];
        $asset->narrate($narration + array_intersect_key($asset->getNarration() ?? [], ['edits' => true, 'composition' => true, 'preview' => true, 'assets' => true]));
        $this->em->flush();

        return $narration;
    }

    /**
     * What is said, in order: the introduction, each step that has a comment,
     * the conclusion, as plain text (no Markdown is read aloud).
     *
     * @return list<array{0:string,1:?int,2:string}>
     */
    public function parts(MediaAssetEntity $asset): array
    {
        $scenario = $asset->getScenario()?->getScenario() ?? [];
        $parts = [];
        $intro = self::said($asset, 'introduction', (string) ($scenario['introduction'] ?? ''));
        if ($intro !== '') {
            $parts[] = ['introduction', null, $intro];
        }
        // From the filmed chapters: a step taken out, then put back, has its voice again.
        foreach (self::kept($asset, $asset->getNarration()['filmed'] ?? $asset->getChapters()) as $chapter) {
            $step = $scenario['etapes'][$chapter['step'] - 1] ?? [];
            $text = self::said($asset, "step:{$chapter['step']}", is_array($step) ? (string) ($step['commentaire'] ?? '') : '');
            if ($text !== '') {
                $parts[] = ['step', $chapter['step'], $text];
            }
        }
        $outro = self::said($asset, 'conclusion', (string) ($scenario['conclusion'] ?? ''));
        if ($outro !== '') {
            $parts[] = ['conclusion', null, $outro];
        }

        return $parts;
    }

    /**
     * The chapters without the steps taken out of the video.
     *
     * @param list<array<string,int>> $chapters
     * @return list<array<string,int>>
     */
    public static function kept(MediaAssetEntity $asset, array $chapters): array
    {
        $removed = $asset->getNarration()['edits']['removed'] ?? [];

        return array_values(array_filter($chapters, static fn(array $c): bool => !in_array($c['step'], is_array($removed) ? $removed : [], true)));
    }

    /** The pace of the voice: 1 as it was said. */
    public static function tempo(MediaAssetEntity $asset): float
    {
        $tempo = $asset->getNarration()['edits']['tempo'] ?? 1;

        return is_int($tempo) || is_float($tempo) ? (float) $tempo : 1.0;
    }

    public static function normalizeRecommendation(mixed $value): ?string
    {
        return match ($value) {
            'keep_original', self::AUDIO_KEEP_ORIGINAL => self::AUDIO_KEEP_ORIGINAL,
            'voiceover_only', self::AUDIO_REPLACE => self::AUDIO_REPLACE,
            'duck_with_cues', self::AUDIO_DUCK => self::AUDIO_DUCK,
            default => null,
        };
    }

    /** Resolved audio mixing mode for montage (creator override -> Astra recommendation -> sensible default). */
    public static function audioMode(MediaAssetEntity $asset): string
    {
        $edit = $asset->getNarration()['edits']['audio_mode'] ?? null;
        if (is_string($edit) && in_array($edit, self::AUDIO_MODES, true)) {
            return $edit;
        }
        $recommended = $asset->getNarration()['video_vision']['recommended_audio_mode'] ?? null;
        $recommended = self::normalizeRecommendation($recommended);
        if ($asset->isIngested() && is_string($recommended) && in_array($recommended, self::AUDIO_MODES, true)) {
            return $recommended;
        }

        return $asset->isIngested() ? self::AUDIO_DUCK : self::AUDIO_REPLACE;
    }

    /** What is said for a part, as plain text: the corrected text when there is one, else the filmed one. */
    public static function said(MediaAssetEntity $asset, string $part, string $filmed): string
    {
        $texts = $asset->getNarration()['edits']['texts'] ?? [];

        return MediaPlayback::plain(is_array($texts) && is_string($texts[$part] ?? null) ? $texts[$part] : $filmed);
    }

    /**
     * What a correction starts from: what each part says now, the voice, the
     * voices to choose from, the pauses, and where the montage is.
     *
     * @return array<string,mixed>
     */
    public function summary(MediaAssetEntity $asset): array
    {
        $provider = $this->voices->current();
        $chosen = $asset->getNarration()['edits']['voice'] ?? null;
        $rawImages = is_array($asset->getNarration()['preview']['images'] ?? null) ? $asset->getNarration()['preview']['images'] : [];
        $frames = is_array($rawImages['frames'] ?? null) ? array_values(array_filter($rawImages['frames'], 'is_string')) : [];
        $hasTitle = is_string($rawImages['title'] ?? null) && $rawImages['title'] !== '';
        $hasCaption = is_string($rawImages['caption'] ?? null) && $rawImages['caption'] !== '';
        $totalPreviews = $asset->is2d() && $frames !== []
            ? count($frames)
            : count($frames) + ($hasTitle ? 1 : 0) + ($hasCaption ? 1 : 0);

        return [
            'said' => array_map(static fn(array $p): array => ['part' => $p[0], 'step' => $p[1], 'text' => $p[2]], $this->parts($asset)),
            'steps' => array_column($asset->getNarration()['filmed'] ?? $asset->getChapters(), 'step'),
            'voice' => is_string($chosen) ? $chosen : $provider->defaultVoice(),
            'voices' => array_column($provider->voices(), 'id'),
            'pauses_seconds' => array_map(static fn(int $ms): float => $ms / 1000, $asset->getNarration()['edits']['pauses'] ?? []),
            'tempo' => self::tempo($asset),
            'audio_mode' => self::audioMode($asset),
            'removed_steps' => array_values($asset->getNarration()['edits']['removed'] ?? []),
            'captions' => Captions::of($asset),
            'montage' => $asset->getMontage(),
            'preview' => $asset->getRetouch(),
            'preview_images' => [
                'total' => $totalPreviews,
                'effects_frames' => count($frames),
                'title_screen' => $hasTitle,
                'subtitles' => $hasCaption,
            ],
        ];
    }
}
