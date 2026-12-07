<?php

declare(strict_types=1);

namespace Ai\Application\Voice;

use Ai\Infrastructure\Voice\ElevenLabsVoice;
use Ai\Infrastructure\Voice\GoogleVoice;
use Ai\Infrastructure\Voice\OpenAiVoice;
use Ai\Infrastructure\Voice\PiperVoice;
use Easy\Container\Attributes\Inject;

/**
 * The voice-over providers and the one in use: OpenAI by default (the
 * founder, 09/11), ElevenLabs, Google (06/12) and Piper to choose in the back office.
 */
class Voices
{
    public const DEFAULT = 'openai';

    /** The same lines for every voice: the founder chooses by ear. */
    public const SAMPLE = "Bonjour. Dans ce tuto, vous allez voir comment saisir une facture fournisseur. "
        . "Cliquez sur « Nouvelle facture », puis renseignez le nom du fournisseur et le montant. "
        . "Enfin, enregistrez : la facture apparaît dans la liste.";

    /** @var array<string,VoiceSynthesizer> */
    private array $providers;

    public function __construct(
        OpenAiVoice $openAi,
        ElevenLabsVoice $elevenLabs,
        PiperVoice $piper,
        GoogleVoice $google,
        #[Inject('option.voice.provider')]
        private ?string $provider = null,
    ) {
        $this->providers = [$openAi->key() => $openAi, $elevenLabs->key() => $elevenLabs, $google->key() => $google, $piper->key() => $piper];
    }

    /** @return array<string,VoiceSynthesizer> */
    public function all(): array
    {
        return $this->providers;
    }

    public function get(string $key): ?VoiceSynthesizer
    {
        return $this->providers[$key] ?? null;
    }

    /** The provider chosen in the back office. */
    public function current(): VoiceSynthesizer
    {
        return $this->providers[(string) $this->provider] ?? $this->providers[self::DEFAULT];
    }
}
