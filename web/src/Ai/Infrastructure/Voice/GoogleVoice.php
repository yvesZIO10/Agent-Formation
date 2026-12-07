<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Voice;

use Ai\Application\Voice\Speech;
use Ai\Application\Voice\VoiceSynthesizer;
use Ai\Application\Voice\VoiceUnavailable;
use Billing\Application\Services\CreditMeter;
use DateTimeImmutable;
use Easy\Container\Attributes\Inject;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Throwable;

/**
 * The voices of Google (Gemini TTS, the founder, 06/12): one call to `generateContent` with an AI Studio key, the
 * sound back as 24 kHz PCM, made into WAV here. French is one of its languages; the founder chooses by ear.
 */
final class GoogleVoice implements VoiceSynthesizer
{
    public const DEFAULT_MODEL = 'gemini-3.8-flash-tts';
    public const DEFAULT_VOICE = 'Kore';

    /** The 30 voices Google gives every TTS model (aistudio.google.com/docs/speech-generation, 06/12). */
    public const VOICES = [
        'Zephyr', 'Puck', 'Charon', 'Kore', 'Fenrir', 'Leda', 'Orus', 'Aoede', 'Callirrhoe', 'Autonoe',
        'Enceladus', 'Iapetus', 'Umbriel', 'Algieba', 'Despina', 'Erinome', 'Algenib', 'Rasalgethi', 'Laomedeia', 'Achernar',
        'Alnilam', 'Schedar', 'Gacrux', 'Pulcherrima', 'Achird', 'Zubenelgenubi', 'Vindemiatrix', 'Sadachbia', 'Sadaltager', 'Sulafat',
    ];

    /**
     * US$ per million tokens, text in and audio out, before and from 1 January 2027 (Google doubles them then).
     * ponytail: two dated prices by hand; read them from the back office if Google moves them again.
     */
    private const PRICES = [
        'gemini-3.8-flash-tts' => [[0.50, 9.00], [1.00, 18.00]],
        'gemini-3.8-flash-lite-tts' => [[0.50, 6.00], [1.00, 12.00]],
    ];

    private const RATE = 24000;

    public function __construct(
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        #[Inject('option.google.api_key')]
        private ?string $apiKey = null,
        #[Inject('option.google.tts_model')]
        private ?string $model = null,
        #[Inject('option.google.voice')]
        private ?string $voice = null,
        private string $baseUrl = 'https://generativelanguage.googleapis.com',
        private ?CreditMeter $meter = null,
    ) {
    }

    public function key(): string
    {
        return 'google';
    }

    public function name(): string
    {
        return 'Google (Gemini)';
    }

    public function isConfigured(): bool
    {
        return trim((string) $this->apiKey) !== '';
    }

    public function voices(): array
    {
        return array_map(static fn(string $v): array => ['id' => $v, 'label' => $v], self::VOICES);
    }

    public function defaultVoice(): string
    {
        $voice = trim((string) $this->voice);

        return in_array($voice, self::VOICES, true) ? $voice : self::DEFAULT_VOICE;
    }

    public function costMicroUsd(string $text, Speech $speech): ?int
    {
        return $speech->costMicroUsd;
    }

    public function synthesize(string $text, ?string $voice = null): Speech
    {
        if (!$this->isConfigured()) {
            throw new VoiceUnavailable('Ajoutez la clé Google (AI Studio) dans les réglages.');
        }
        $voice = in_array($voice, self::VOICES, true) ? $voice : $this->defaultVoice();
        $model = $this->model();
        $body = [
            'contents' => [['role' => 'user', 'parts' => [['text' => $text]]]],
            'generationConfig' => [
                'responseModalities' => ['AUDIO'],
                'speechConfig' => ['voiceConfig' => ['prebuiltVoiceConfig' => ['voiceName' => $voice]]],
            ],
        ];
        try {
            $response = $this->http->withHttpsOnly()->withMaxBytes(60 * 1024 * 1024)->withMaxDuration(180.0)->sendRequest(
                $this->requests->createRequest('POST', "{$this->baseUrl}/v1beta/models/{$model}:generateContent")
                    ->withHeader('x-goog-api-key', trim((string) $this->apiKey))
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->streams->createStream(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))),
            );
        } catch (Throwable $e) {
            throw new VoiceUnavailable('Google injoignable.', previous: $e);
        }
        $answer = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !is_array($answer)) {
            $why = is_array($answer) && is_string($answer['error']['message'] ?? null) ? ' : ' . mb_substr($answer['error']['message'], 0, 200) : '.';
            throw new VoiceUnavailable('Google a répondu ' . $response->getStatusCode() . $why);
        }
        $part = $answer['candidates'][0]['content']['parts'][0]['inlineData'] ?? null;
        $audio = is_array($part) && is_string($part['data'] ?? null) ? base64_decode($part['data'], true) : false;
        if (!is_string($audio) || $audio === '') {
            throw new VoiceUnavailable('Google n’a rendu aucun son.');
        }
        // `audio/L16;codec=pcm;rate=24000` most often; a WAV is taken as it is.
        $mime = strtolower((string) ($part['mimeType'] ?? ''));
        $speech = str_contains($mime, 'wav') || str_starts_with($audio, 'RIFF')
            ? Speech::fromWav($audio)
            : Speech::fromPcm($audio, preg_match('/rate=(\d+)/', $mime, $m) === 1 ? (int) $m[1] : self::RATE);

        $usage = is_array($answer['usageMetadata'] ?? null) ? $answer['usageMetadata'] : [];
        [$in, $out] = self::PRICES[$model][new DateTimeImmutable() >= new DateTimeImmutable('2027-01-01') ? 1 : 0] ?? [0.0, 0.0];
        $cost = (int) round(((int) ($usage['promptTokenCount'] ?? 0) * $in + (int) ($usage['candidatesTokenCount'] ?? 0) * $out));

        // Paid in credits from the company, on its lines of « Coûts et crédits » (the unified credit, 07/12).
        $this->meter?->charge('voice', [
            "google/{$model}:text_in" => (int) ($usage['promptTokenCount'] ?? 0),
            "google/{$model}:audio_out" => (int) ($usage['candidatesTokenCount'] ?? 0),
        ], $model);

        return $cost > 0 ? $speech->withCost($cost) : $speech;
    }

    private function model(): string
    {
        $model = trim((string) $this->model);

        return preg_match('/\A[a-z0-9.\-]{3,64}\z/', $model) === 1 ? $model : self::DEFAULT_MODEL;
    }
}
