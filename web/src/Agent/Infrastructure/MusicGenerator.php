<?php

declare(strict_types=1);

namespace Agent\Infrastructure;

use Billing\Application\Services\CreditMeter;
use Easy\Container\Attributes\Inject;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;
use Shared\Infrastructure\Http\GuardedClientInterface;

/**
 * Generates bespoke studio music tracks via Google Lyria 3 on OpenRouter
 * (`google/lyria-3-clip-preview` for ~30s launch films, `google/lyria-3-pro-preview`
 * for full-length 2-3 min modules). Uses streaming SSE (`stream: true`,
 * `modalities: ['text', 'audio']`) as required by OpenRouter audio output models,
 * and automatically retries once on upstream `RECITATION` rejections.
 */
class MusicGenerator
{
    public const CLIP_MODEL = 'google/lyria-3-clip-preview';
    public const PRO_MODEL = 'google/lyria-3-pro-preview';

    public const MODELS = [
        self::CLIP_MODEL => 'Google Lyria 3 Clip (~30 s, défaut)',
        self::PRO_MODEL => 'Google Lyria 3 Pro (piste complète)',
    ];

    private const MAX_SECONDS = 150.0;
    private const MAX_BYTES = 24 * 1024 * 1024;
    private const INSTRUMENTAL_SUFFIX = ' Pure original instrumental background score, strictly NO vocals, NO singing, NO spoken words, NO lyrics. Clean modern studio mix.';

    public function __construct(
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        #[Inject('option.openrouter.api_key')]
        private ?string $openRouterKey = null,
        #[Inject('option.openrouter.music_model')]
        private ?string $openRouterMusicModel = null,
        private string $openRouterUrl = 'https://openrouter.ai/api',
        private ?CreditMeter $meter = null,
    ) {
    }

    public function isConfigured(): bool
    {
        return trim((string) $this->openRouterKey) !== '';
    }

    public function modelForMode(string $mode = 'clip'): string
    {
        if ($mode === 'full' || $mode === 'pro') {
            return self::PRO_MODEL;
        }
        $configured = trim((string) $this->openRouterMusicModel);
        if ($configured !== '' && str_contains(strtolower($configured), 'lyria')) {
            return $configured;
        }

        return self::CLIP_MODEL;
    }

    /**
     * Generates a stereo MP3 music track via OpenRouter Lyria 3.
     *
     * @return array{bytes:string,mime:string,ext:string,provider:string,model:string,notes:string}
     */
    public function generate(
        string $prompt,
        string $durationMode = 'clip',
        bool $allowVocals = false,
        ?string $model = null,
    ): array {
        if (!$this->isConfigured()) {
            throw new RuntimeException("La génération musicale (OpenRouter) n'est pas configurée sur cette plateforme (clé API manquante).");
        }
        $basePrompt = trim($prompt);
        if ($basePrompt === '') {
            throw new RuntimeException('Décris la musique souhaitée (genre, instruments, ambiance, tempo).');
        }
        $fullPrompt = $allowVocals ? $basePrompt : ($basePrompt . self::INSTRUMENTAL_SUFFIX);
        $modelKey = trim((string) $model) ?: $this->modelForMode($durationMode);

        $attempts = [
            $fullPrompt,
            $fullPrompt . ' Compose an entirely fresh, unique chord progression and original melody.',
        ];
        $lastError = 'La génération musicale a échoué.';
        foreach ($attempts as $idx => $attemptPrompt) {
            try {
                return $this->requestViaOpenRouter($attemptPrompt, $modelKey);
            } catch (RuntimeException $e) {
                $lastError = $e->getMessage();
                if ($idx === 0 && str_contains(strtoupper($lastError), 'RECITATION')) {
                    continue;
                }
                throw $e;
            }
        }

        throw new RuntimeException($lastError);
    }

    /** @return array{bytes:string,mime:string,ext:string,provider:string,model:string,notes:string} */
    private function requestViaOpenRouter(string $prompt, string $modelKey): array
    {
        $payload = json_encode([
            'model' => $modelKey,
            'modalities' => ['text', 'audio'],
            'audio' => ['format' => 'mp3'],
            'stream' => true,
            'messages' => [
                ['role' => 'user', 'content' => $prompt],
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $request = $this->requests->createRequest('POST', rtrim($this->openRouterUrl, '/') . '/v1/chat/completions')
            ->withHeader('Authorization', 'Bearer ' . trim((string) $this->openRouterKey))
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Title', 'Agent-Formation')
            ->withBody($this->streams->createStream($payload));

        $response = $this->client($this->openRouterUrl)->sendRequest($request);
        $raw = (string) $response->getBody();
        if ($response->getStatusCode() !== 200) {
            $err = json_decode($raw, true)['error']['message'] ?? '';
            throw new RuntimeException("OpenRouter musique ({$modelKey}) a répondu " . $response->getStatusCode() . ($err !== '' ? " : {$err}" : '.'));
        }

        [$bytes, $notes, $finishError] = self::parseSseAudio($raw);
        // Crédit unifié: the price OpenRouter billed, in the usage of the last event; paid even when the track is unusable.
        if (preg_match_all('/"cost"\s*:\s*([0-9]+(?:\.[0-9]+)?(?:[eE][-+]?[0-9]+)?)/', $raw, $costs) > 0) {
            $this->meter?->charge('media', ['real:music' => (float) end($costs[1])], $modelKey);
        }
        if ($bytes === null || strlen($bytes) < 2048) {
            $detail = $finishError !== '' ? " ({$finishError})" : '';
            throw new RuntimeException("OpenRouter musique ({$modelKey}) n'a renvoyé aucune piste audio exploitable{$detail}.");
        }

        [$mime, $ext] = self::detectAudioFormat($bytes);

        return [
            'bytes' => $bytes,
            'mime' => $mime,
            'ext' => $ext,
            'provider' => 'openrouter',
            'model' => $modelKey,
            'notes' => trim($notes),
        ];
    }

    /**
     * Parses an OpenRouter SSE stream (or non-stream JSON fallback) and extracts the concatenated base64 audio bytes.
     *
     * @return array{0:?string,1:string,2:string} [audioBytes, notesText, errorReason]
     */
    public static function parseSseAudio(string $raw): array
    {
        $audioB64 = [];
        $textParts = [];
        $errorReason = '';

        // Support non-stream JSON fallback gracefully if a proxy buffers it.
        $trimmed = ltrim($raw);
        if (str_starts_with($trimmed, '{')) {
            $json = json_decode($trimmed, true);
            if (is_array($json)) {
                if (is_array($json['error'] ?? null)) {
                    return [null, '', (string) ($json['error']['message'] ?? 'error')];
                }
                $msg = $json['choices'][0]['message'] ?? [];
                $b64 = is_string($msg['audio']['data'] ?? null) ? $msg['audio']['data'] : '';
                $bin = $b64 !== '' ? base64_decode($b64, true) : false;
                $notes = is_string($msg['content'] ?? null) ? $msg['content'] : '';
                $err = (string) ($json['choices'][0]['native_finish_reason'] ?? '');

                return [is_string($bin) && $bin !== '' ? $bin : null, $notes, $err];
            }
        }

        foreach (preg_split("/\r?\n/", $raw) ?: [] as $line) {
            $line = trim($line);
            if (!str_starts_with($line, 'data:')) {
                continue;
            }
            $data = trim(substr($line, 5));
            if ($data === '' || $data === '[DONE]') {
                continue;
            }
            $ev = json_decode($data, true);
            if (!is_array($ev)) {
                continue;
            }
            if (is_array($ev['error'] ?? null)) {
                $errorReason = (string) ($ev['error']['message'] ?? 'error');
                continue;
            }
            $choice = $ev['choices'][0] ?? [];
            $finish = (string) ($choice['finish_reason'] ?? '');
            $native = (string) ($choice['native_finish_reason'] ?? '');
            if ($finish === 'error' || ($native !== '' && strtoupper($native) !== 'STOP')) {
                $errorReason = $native !== '' ? $native : $finish;
            }
            $delta = is_array($choice['delta'] ?? null) ? $choice['delta'] : [];
            if (is_string($delta['content'] ?? null)) {
                $textParts[] = $delta['content'];
            }
            if (is_string($delta['audio']['data'] ?? null) && $delta['audio']['data'] !== '') {
                $audioB64[] = $delta['audio']['data'];
            }
        }

        $joined = implode('', $audioB64);
        if ($joined === '') {
            return [null, implode('', $textParts), $errorReason];
        }
        $decoded = base64_decode($joined, true);

        return [is_string($decoded) && $decoded !== '' ? $decoded : null, implode('', $textParts), $errorReason];
    }

    /** @return array{0:string,1:string} */
    public static function detectAudioFormat(string $bytes): array
    {
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WAVE') {
            return ['audio/wav', 'wav'];
        }
        if (str_starts_with($bytes, 'OggS')) {
            return ['audio/ogg', 'ogg'];
        }
        if (str_starts_with($bytes, 'fLaC')) {
            return ['audio/flac', 'flac'];
        }

        return ['audio/mpeg', 'mp3'];
    }

    private function client(string $url): GuardedClientInterface
    {
        $http = str_starts_with($url, 'https://') ? $this->http->withHttpsOnly() : $this->http;

        return $http
            ->withMaxBytes(self::MAX_BYTES)
            ->withMaxDuration(self::MAX_SECONDS)
            ->withIdleTimeout(self::MAX_SECONDS);
    }
}
