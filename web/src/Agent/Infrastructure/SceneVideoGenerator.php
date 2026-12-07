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
 * Generates high-craft AI video clips (MP4) via OpenRouter's unified Video Generation API
 * (`/api/v1/videos`), defaulting to Google Veo 3.1 (1080p) with support for Veo 3.1 Fast,
 * ByteDance Seedance 2.5, Black Forest Labs FLUX.3 Video, Alibaba Wan 3.0 Prime,
 * xAI Grok Imagine Video 1.5, and Google Gemini Omni 1.2 Flash.
 *
 * Supports parallel batch submission so generating 2–3 clips for a lesson finishes in ~1 clip's time.
 */
class SceneVideoGenerator
{
    public const DEFAULT_MODEL = 'bytedance/seedance-2.5';
    public const FAST_MODEL = 'google/veo-3.1-fast';
    public const MULTIASPECT_MODEL = 'bytedance/seedance-2.5';

    public const MODELS = [
        'bytedance/seedance-2.5' => 'ByteDance Seedance 2.5 (1080p, tous formats — défaut)',
        'bytedance/seedance-2.5-flash' => 'ByteDance Seedance 2.5 Flash (rapide)',
        'google/veo-3.1' => 'Google Veo 3.1 (cinéma 1080p)',
        'google/veo-3.1-fast' => 'Google Veo 3.1 Fast (rapide 1080p)',
        'black-forest-labs/flux-3-video' => 'FLUX.3 Video (cinéma contrôlé 1080p)',
        'alibaba/wan-3.0-prime' => 'Alibaba Wan 3.0 Prime (rapide 1080p)',
        'x-ai/grok-imagine-video-1.5' => 'Grok Imagine Video 1.5 (1080p)',
        'google/gemini-omni-1.2-flash' => 'Google Gemini Omni 1.2 Flash (1080p)',
    ];

    private const SUBMIT_TIMEOUT_S = 45.0;
    private const POLL_TIMEOUT_S = 30.0;
    private const DOWNLOAD_TIMEOUT_S = 120.0;
    private const MAX_WAIT_S = 330.0;
    private const POLL_INTERVAL_US = 4_500_000;
    private const MAX_DOWNLOAD_BYTES = 120 * 1024 * 1024;
    private const CINEMA_SUFFIX = ' Smooth cinematic camera motion, high production value, crisp natural lighting, strictly NO text, NO letters, NO words, NO subtitles, NO logos, NO watermarks.';

    public function __construct(
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        #[Inject('option.openrouter.api_key')]
        private ?string $openRouterKey = null,
        #[Inject('option.openrouter.video_model')]
        private ?string $videoModel = null,
        private string $openRouterUrl = 'https://openrouter.ai/api',
        private ?CreditMeter $meter = null,
    ) {
    }

    public function isConfigured(): bool
    {
        return trim((string) $this->openRouterKey) !== '';
    }

    public function configuredModel(string $quality = 'cinema'): string
    {
        $configured = trim((string) $this->videoModel);
        if ($quality === 'fast') {
            if ($configured !== '' && str_contains(strtolower($configured), 'fast')) {
                return $configured;
            }

            return self::FAST_MODEL;
        }

        return $configured !== '' ? $configured : self::DEFAULT_MODEL;
    }

    /**
     * Generates one or more video clips in parallel (submits all jobs immediately, then polls together).
     *
     * @param list<array{prompt:string,duration?:int,aspect?:string,resolution?:string,quality?:string,model?:?string}> $specs
     * @return list<array{bytes:string,mime:string,ext:string,provider:string,model:string,duration:int,cost_usd:?float}>
     */
    public function generateBatch(array $specs): array
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException("La clé OpenRouter n'est pas configurée dans l'administration.");
        }
        if ($specs === []) {
            return [];
        }

        $jobs = [];
        foreach ($specs as $idx => $spec) {
            $prompt = trim($spec['prompt']);
            if ($prompt === '') {
                throw new RuntimeException('Chaque clip vidéo doit avoir une description.');
            }
            $quality = is_string($spec['quality'] ?? null) ? $spec['quality'] : 'cinema';
            $aspect = in_array($spec['aspect'] ?? '16:9', ['16:9', '9:16', '1:1', '4:3', '21:9'], true)
                ? (string) $spec['aspect']
                : '16:9';
            $resolution = in_array($spec['resolution'] ?? '1080p', ['720p', '1080p'], true)
                ? (string) $spec['resolution']
                : '1080p';
            $requestedModel = is_string($spec['model'] ?? null) && trim($spec['model']) !== ''
                ? trim($spec['model'])
                : $this->configuredModel($quality);

            // Veo 3.1 and Gemini Omni only support 16:9 and 9:16; automatically route square/4:3/21:9 to Seedance 2.5.
            $modelKey = self::resolveModelForAspect($requestedModel, $aspect);
            $duration = self::normalizeDuration($modelKey, (int) ($spec['duration'] ?? 6));
            $submitted = $this->submitJob($modelKey, $prompt . self::CINEMA_SUFFIX, $duration, $aspect, $resolution);

            $jobs[$idx] = [
                'id' => $submitted['id'],
                'polling_url' => $submitted['polling_url'],
                'model' => $modelKey,
                'duration' => $duration,
                'done' => false,
                'result' => null,
            ];
        }

        $deadline = microtime(true) + self::MAX_WAIT_S;
        $remaining = count($jobs);

        while ($remaining > 0) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('La génération vidéo OpenRouter a dépassé le délai maximal de 5 minutes.');
            }
            usleep(self::POLL_INTERVAL_US);

            // By key, not by reference: the type of each job stays known to static analysis.
            foreach (array_keys($jobs) as $idx) {
                $job = $jobs[$idx];
                if ($job['done']) {
                    continue;
                }
                $poll = $this->pollJob($job['polling_url']);
                $status = strtolower((string) ($poll['status'] ?? 'processing'));

                if (in_array($status, ['completed', 'succeeded', 'done'], true)) {
                    [$bytes, $mime] = $this->downloadVideo($poll);
                    $cost = isset($poll['usage']['cost']) && is_numeric($poll['usage']['cost'])
                        ? (float) $poll['usage']['cost']
                        : null;
                    $jobs[$idx]['done'] = true;
                    // Crédit unifié: the price OpenRouter billed for this video.
                    $this->meter?->charge('media', ['real:video' => $cost], $job['model']);
                    $jobs[$idx]['result'] = [
                        'bytes' => $bytes,
                        'mime' => $mime,
                        'ext' => 'mp4',
                        'provider' => 'openrouter',
                        'model' => $job['model'],
                        'duration' => $job['duration'],
                        'cost_usd' => $cost,
                    ];
                    $remaining--;
                } elseif (in_array($status, ['failed', 'cancelled', 'canceled', 'expired', 'error'], true)) {
                    $err = (string) ($poll['error']['message'] ?? $poll['error'] ?? $poll['message'] ?? "statut {$status}");
                    throw new RuntimeException("Génération vidéo OpenRouter ({$job['model']}) échouée : {$err}");
                }
            }
        }

        $out = [];
        foreach ($jobs as $job) {
            if (!is_array($job['result'])) {
                throw new RuntimeException('Résultat vidéo OpenRouter incomplet.');
            }
            $out[] = $job['result'];
        }

        return $out;
    }

    /**
     * Generates a single AI video clip (convenience wrapper over `generateBatch`).
     *
     * @return array{bytes:string,mime:string,ext:string,provider:string,model:string,duration:int,cost_usd:?float}
     */
    public function generate(
        string $prompt,
        int $duration = 6,
        string $aspect = '16:9',
        string $resolution = '1080p',
        string $quality = 'cinema',
        ?string $model = null,
    ): array {
        return $this->generateBatch([[
            'prompt' => $prompt,
            'duration' => $duration,
            'aspect' => $aspect,
            'resolution' => $resolution,
            'quality' => $quality,
            'model' => $model,
        ]])[0];
    }

    public static function resolveModelForAspect(string $modelKey, string $aspect): string
    {
        $lower = strtolower($modelKey);
        if (
            !in_array($aspect, ['16:9', '9:16'], true)
            && (str_starts_with($lower, 'google/veo-') || str_starts_with($lower, 'google/gemini-omni-') || str_starts_with($lower, 'runway/gen-'))
        ) {
            return self::MULTIASPECT_MODEL;
        }

        return $modelKey;
    }

    public static function normalizeDuration(string $modelKey, int $requested): int
    {
        $lower = strtolower($modelKey);
        if (str_starts_with($lower, 'google/veo-')) {
            if ($requested <= 4) {
                return 4;
            }
            if ($requested <= 6) {
                return 6;
            }

            return 8;
        }
        if (str_starts_with($lower, 'black-forest-labs/flux-3')) {
            return max(5, min(12, $requested));
        }
        if (str_starts_with($lower, 'bytedance/seedance')) {
            return max(4, min(12, $requested));
        }
        if (str_starts_with($lower, 'minimax/hailuo-2.3')) {
            return $requested <= 7 ? 6 : 10;
        }

        return max(4, min(10, $requested));
    }

    /** @return array{id:string,polling_url:string} */
    private function submitJob(string $modelKey, string $prompt, int $duration, string $aspect, string $resolution): array
    {
        $body = [
            'model' => $modelKey,
            'prompt' => $prompt,
            'duration' => $duration,
            'aspect_ratio' => $aspect,
            'resolution' => $resolution,
        ];
        // Request silent output when the model allows disabling native audio (saves ~50% on Veo 3.1 and avoids noise under voice-over).
        if (!str_starts_with(strtolower($modelKey), 'runway/') && !str_starts_with(strtolower($modelKey), 'minimax/hailuo-2.3')) {
            $body['generate_audio'] = false;
        }

        $payload = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $request = $this->requests->createRequest('POST', $this->openRouterUrl . '/v1/videos')
            ->withHeader('Authorization', 'Bearer ' . trim((string) $this->openRouterKey))
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Title', 'Agent-Formation')
            ->withBody($this->streams->createStream($payload));

        $response = $this->client($this->openRouterUrl, self::SUBMIT_TIMEOUT_S, 2 * 1024 * 1024)->sendRequest($request);
        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();
        $data = json_decode($raw, true);

        if ($status < 200 || $status >= 300 || !is_array($data)) {
            $err = is_array($data) ? (string) ($data['error']['message'] ?? $data['message'] ?? '') : '';
            throw new RuntimeException("OpenRouter vidéo ({$modelKey}) a répondu {$status}" . ($err !== '' ? " : {$err}" : '.'));
        }

        $id = is_string($data['id'] ?? null) ? trim($data['id']) : '';
        $polling = is_string($data['polling_url'] ?? null) && trim($data['polling_url']) !== ''
            ? trim($data['polling_url'])
            : ($id !== '' ? "/api/v1/videos/{$id}" : '');
        if ($id === '' || $polling === '') {
            throw new RuntimeException("OpenRouter vidéo n'a renvoyé aucun identifiant de tâche.");
        }

        return ['id' => $id, 'polling_url' => $polling];
    }

    /** @return array<string,mixed> */
    private function pollJob(string $pollingUrl): array
    {
        $url = $this->absoluteOpenRouterUrl($pollingUrl);
        $request = $this->requests->createRequest('GET', $url)
            ->withHeader('Authorization', 'Bearer ' . trim((string) $this->openRouterKey))
            ->withHeader('Accept', 'application/json');

        $response = $this->client($url, self::POLL_TIMEOUT_S, 2 * 1024 * 1024)->sendRequest($request);
        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();
        $data = json_decode($raw, true);
        if ($status < 200 || $status >= 300 || !is_array($data)) {
            $err = is_array($data) ? (string) ($data['error']['message'] ?? '') : '';
            throw new RuntimeException("Suivi vidéo OpenRouter a répondu {$status}" . ($err !== '' ? " : {$err}" : '.'));
        }

        return $data;
    }

    /**
     * Downloads the finished MP4 clip using OpenRouter's authenticated content proxy (`unsigned_urls[0]`)
     * with fallback to direct signed storage URL (`urls[0]`).
     *
     * @param array<string,mixed> $poll
     * @return array{0:string,1:string}
     */
    private function downloadVideo(array $poll): array
    {
        $unsigned = is_array($poll['unsigned_urls'] ?? null) ? ($poll['unsigned_urls'][0] ?? null) : null;
        $signed = is_array($poll['urls'] ?? null) ? ($poll['urls'][0] ?? null) : null;

        $candidates = [];
        if (is_string($unsigned) && $unsigned !== '') {
            $candidates[] = [$this->absoluteOpenRouterUrl($unsigned), true];
        }
        if (is_string($signed) && $signed !== '') {
            $candidates[] = [$this->absoluteOpenRouterUrl($signed), false];
        }
        if ($candidates === [] && is_string($poll['id'] ?? null) && $poll['id'] !== '') {
            $candidates[] = [$this->openRouterUrl . '/v1/videos/' . rawurlencode($poll['id']) . '/content', true];
        }
        if ($candidates === []) {
            throw new RuntimeException("OpenRouter vidéo terminée sans lien de téléchargement.");
        }

        $lastErr = '';
        foreach ($candidates as [$url, $withAuth]) {
            $request = $this->requests->createRequest('GET', $url);
            if ($withAuth) {
                $request = $request->withHeader('Authorization', 'Bearer ' . trim((string) $this->openRouterKey));
            }
            $response = $this->client($url, self::DOWNLOAD_TIMEOUT_S, self::MAX_DOWNLOAD_BYTES)->sendRequest($request);
            $code = $response->getStatusCode();
            if ($code >= 200 && $code < 300) {
                $bytes = (string) $response->getBody();
                if (strlen($bytes) > 5000 && str_contains(substr($bytes, 0, 64), 'ftyp')) {
                    return [$bytes, 'video/mp4'];
                }
                $lastErr = 'fichier MP4 invalide ou vide (' . strlen($bytes) . ' octets)';
            } else {
                $lastErr = "HTTP {$code}";
            }
        }

        throw new RuntimeException("Téléchargement de la vidéo OpenRouter impossible : {$lastErr}.");
    }

    private function absoluteOpenRouterUrl(string $pathOrUrl): string
    {
        if (str_starts_with($pathOrUrl, 'https://') || str_starts_with($pathOrUrl, 'http://')) {
            return $pathOrUrl;
        }
        $origin = preg_replace('#/api\z#', '', rtrim($this->openRouterUrl, '/')) ?? 'https://openrouter.ai';

        return $origin . '/' . ltrim($pathOrUrl, '/');
    }

    private function client(string $url, float $timeoutS, int $maxBytes): GuardedClientInterface
    {
        $http = str_starts_with($url, 'https://') ? $this->http->withHttpsOnly() : $this->http;

        return $http
            ->withMaxBytes($maxBytes)
            ->withMaxDuration($timeoutS)
            ->withIdleTimeout($timeoutS);
    }
}
