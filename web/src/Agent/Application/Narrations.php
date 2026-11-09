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
 */
class Narrations
{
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
        $voice = $provider->defaultVoice();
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
        // The filmed chapters stay: the next montage starts from them. The old placements go with the old voice.
        $asset->narrate($narration + array_intersect_key($asset->getNarration() ?? [], ['filmed' => true]));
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
        $intro = MediaPlayback::plain((string) ($scenario['introduction'] ?? ''));
        if ($intro !== '') {
            $parts[] = ['introduction', null, $intro];
        }
        foreach ($asset->getChapters() as $chapter) {
            $step = $scenario['etapes'][$chapter['step'] - 1] ?? [];
            $text = MediaPlayback::plain(is_array($step) ? (string) ($step['commentaire'] ?? '') : '');
            if ($text !== '') {
                $parts[] = ['step', $chapter['step'], $text];
            }
        }
        $outro = MediaPlayback::plain((string) ($scenario['conclusion'] ?? ''));
        if ($outro !== '') {
            $parts[] = ['conclusion', null, $outro];
        }

        return $parts;
    }
}
