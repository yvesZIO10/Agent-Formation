<?php

declare(strict_types=1);

namespace Ai\Application\Voice;

/**
 * A voice-over provider (brief § 228): the platform keeps its key, the
 * workstations never see it. Every provider gives back WAV, so the length
 * of a track is read without any tool, and the media worker mixes it as is.
 */
interface VoiceSynthesizer
{
    /** `openai`, `elevenlabs`, `piper`: the value of the option `voice.provider`. */
    public function key(): string;

    public function name(): string;

    /** Its key or its address is set: it can speak. */
    public function isConfigured(): bool;

    /** @return list<array{id:string,label:string}> The voices it offers in French. */
    public function voices(): array;

    /** The voice chosen in the back office, or its first one. */
    public function defaultVoice(): string;

    /** @throws VoiceUnavailable The provider refused or could not be reached. */
    public function synthesize(string $text, ?string $voice = null): Speech;

    /**
     * What a track made of this text cost, in millionths of a dollar, from
     * the public price of the provider. Null when its plan, not the call,
     * is what is paid (ElevenLabs credits).
     */
    public function costMicroUsd(string $text, Speech $speech): ?int;
}
