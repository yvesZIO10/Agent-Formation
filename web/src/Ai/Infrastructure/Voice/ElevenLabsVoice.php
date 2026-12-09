<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Voice;

use Billing\Application\Services\CreditMeter;
use Ai\Application\Voice\Speech;
use Ai\Application\Voice\VoiceSynthesizer;
use Ai\Application\Voice\VoiceUnavailable;
use Easy\Container\Attributes\Inject;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Throwable;

/** The voices of ElevenLabs, multilingual: raw PCM at 24 kHz, made into WAV here. */
final class ElevenLabsVoice implements VoiceSynthesizer
{
    private const RATE = 24000;
    private const MODEL = 'eleven_multilingual_v2';

    public function __construct(
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        #[Inject('option.elevenlabs.api_key')]
        private ?string $apiKey = null,
        #[Inject('option.elevenlabs.voice_id')]
        private ?string $voice = null,
        #[Inject('option.elevenlabs.tts_model')]
        private ?string $model = null,
        private string $baseUrl = 'https://api.elevenlabs.io',
        private ?CreditMeter $meter = null,
    ) {
    }

    public function key(): string
    {
        return 'elevenlabs';
    }

    public function name(): string
    {
        return 'ElevenLabs';
    }

    public function isConfigured(): bool
    {
        return trim((string) $this->apiKey) !== '';
    }

    public function voices(): array
    {
        if (!$this->isConfigured()) {
            return [];
        }
        try {
            $response = $this->client()->sendRequest($this->request('GET', '/v1/voices'));
        } catch (Throwable) {
            return [];
        }
        $voices = json_decode((string) $response->getBody(), true)['voices'] ?? [];
        $list = [];
        foreach (is_array($voices) ? $voices : [] as $v) {
            if (is_array($v) && is_string($v['voice_id'] ?? null)) {
                $list[] = ['id' => $v['voice_id'], 'label' => (string) ($v['name'] ?? $v['voice_id'])];
            }
        }

        return $list;
    }

    public function defaultVoice(): string
    {
        return trim((string) $this->voice);
    }

    /** ElevenLabs takes credits from its plan, about one a character: the characters are kept, not a price. */
    public function costMicroUsd(string $text, Speech $speech): ?int
    {
        return null;
    }

    public function synthesize(string $text, ?string $voice = null): Speech
    {
        $voice = trim((string) ($voice ?? $this->defaultVoice()));
        if (preg_match('/\A[A-Za-z0-9]{8,64}\z/', $voice) !== 1) {
            throw new VoiceUnavailable('Choisissez une voix ElevenLabs dans les réglages.');
        }
        $model = trim((string) $this->model);
        if (preg_match('/\A[a-z0-9_\-]{3,64}\z/', $model) !== 1) {
            $model = self::MODEL;
        }
        try {
            $response = $this->client()->sendRequest(
                $this->request('POST', "/v1/text-to-speech/{$voice}?output_format=pcm_" . self::RATE)
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->streams->createStream(json_encode(['text' => $text, 'model_id' => $model], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))),
            );
        } catch (Throwable $e) {
            throw new VoiceUnavailable('ElevenLabs injoignable.', previous: $e);
        }
        if ($response->getStatusCode() !== 200) {
            throw new VoiceUnavailable('ElevenLabs a répondu ' . $response->getStatusCode() . '.');
        }

        // Crédit unifié: ElevenLabs counts the characters read.
        $this->meter?->charge('voice', ['elevenlabs:characters' => mb_strlen($text)], $model);

        return Speech::fromPcm((string) $response->getBody(), self::RATE);
    }

    private function client(): GuardedClientInterface
    {
        return $this->http->withHttpsOnly()->withMaxBytes(50 * 1024 * 1024)->withMaxDuration(120.0);
    }

    private function request(string $method, string $path): RequestInterface
    {
        return $this->requests->createRequest($method, $this->baseUrl . $path)->withHeader('xi-api-key', trim((string) $this->apiKey));
    }
}
