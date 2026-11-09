<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Voice;

use Ai\Application\Voice\Speech;
use Ai\Application\Voice\VoiceSynthesizer;
use Ai\Application\Voice\VoiceUnavailable;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Throwable;

/** The voices of OpenAI (`/v1/audio/speech`), the default voice-over of the founder (09/11). */
final class OpenAiVoice implements VoiceSynthesizer
{
    public const VOICES = ['alloy', 'ash', 'ballad', 'coral', 'echo', 'fable', 'nova', 'onyx', 'sage', 'shimmer', 'verse'];
    private const MODEL = 'gpt-4o-mini-tts';
    /** What the model is asked, for every voice: a trainer who explains, in French. */
    private const TONE = "Parle en français, d'une voix calme, claire et posée, comme un formateur qui montre un logiciel à un collègue.";

    public function __construct(
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        #[Inject('option.openai.api_key')]
        private ?string $apiKey = null,
        #[Inject('option.openai.voice')]
        private ?string $voice = null,
        #[Inject('option.openai.tts_model')]
        private ?string $model = null,
        private string $baseUrl = 'https://api.openai.com',
    ) {
    }

    public function key(): string
    {
        return 'openai';
    }

    public function name(): string
    {
        return 'OpenAI';
    }

    public function isConfigured(): bool
    {
        return trim((string) $this->apiKey) !== '';
    }

    public function voices(): array
    {
        return array_map(static fn(string $v): array => ['id' => $v, 'label' => ucfirst($v)], self::VOICES);
    }

    public function defaultVoice(): string
    {
        return in_array($this->voice, self::VOICES, true) ? (string) $this->voice : 'coral';
    }

    /**
     * OpenAI's prices (11/2026): tts-1 at $15 and tts-1-hd at $30 the million
     * characters; the gpt-4o models by tokens, about $0.015 the minute of voice.
     */
    public function costMicroUsd(string $text, Speech $speech): int
    {
        return match (trim((string) $this->model) ?: self::MODEL) {
            'tts-1' => 15 * mb_strlen($text),
            'tts-1-hd' => 30 * mb_strlen($text),
            default => (int) ceil($speech->durationMs * 15_000 / 60_000),
        };
    }

    public function synthesize(string $text, ?string $voice = null): Speech
    {
        $voice ??= $this->defaultVoice();
        if (!in_array($voice, self::VOICES, true)) {
            throw new VoiceUnavailable("OpenAI n'a pas de voix « {$voice} ».");
        }
        $model = trim((string) $this->model) ?: self::MODEL;
        $body = ['model' => $model, 'voice' => $voice, 'input' => $text, 'response_format' => 'wav'];
        if (str_contains($model, 'gpt-4o')) {
            $body['instructions'] = self::TONE;
        }
        try {
            $response = $this->http->withHttpsOnly()->withMaxBytes(50 * 1024 * 1024)->withMaxDuration(120.0)->sendRequest(
                $this->requests->createRequest('POST', $this->baseUrl . '/v1/audio/speech')
                    ->withHeader('Authorization', 'Bearer ' . trim((string) $this->apiKey))
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->streams->createStream(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))),
            );
        } catch (Throwable $e) {
            throw new VoiceUnavailable('OpenAI injoignable.', previous: $e);
        }
        if ($response->getStatusCode() !== 200) {
            // OpenAI may quote the key it refused: never in a message.
            $error = str_replace(trim((string) $this->apiKey), '***', (string) (json_decode((string) $response->getBody(), true)['error']['message'] ?? ''));
            throw new VoiceUnavailable('OpenAI a répondu ' . $response->getStatusCode() . ($error !== '' ? ' : ' . mb_substr($error, 0, 200) : '.'));
        }
        try {
            return Speech::fromWav((string) $response->getBody());
        } catch (InvalidArgumentException $e) {
            throw new VoiceUnavailable("OpenAI n'a pas rendu de son lisible.", previous: $e);
        }
    }
}
