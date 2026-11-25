<?php

declare(strict_types=1);

namespace Agent\Infrastructure;

use Easy\Container\Attributes\Inject;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Throwable;

/**
 * Generates high-craft raster scene images (studio photography, editorial illustrations,
 * 3D product renders, architectural backdrops) via OpenRouter's unified `/api/v1/images`
 * endpoint (defaulting to Google Nano Banana 2.1, with FLUX 3 Image, Seedream 5.5,
 * OpenAI GPT Image 2.6 Sunburst, and Qwen Image 2.1 Pro). Strictly raster (no Recraft SVG).
 */
class SceneVisualGenerator
{
    public const OPENROUTER_DEFAULT_MODEL = 'google/gemini-nano-banana-2.1';
    public const OPENAI_DEFAULT_MODEL = 'gpt-image-2.6-sunburst';

    public const MODELS = [
        'google/gemini-nano-banana-2.1' => 'Google Nano Banana 2.1 (défaut)',
        'black-forest-labs/flux-3-image' => 'Black Forest Labs FLUX 3 Image',
        'bytedance-seed/seedream-5-5' => 'ByteDance Seedream 5.5',
        'openai/gpt-image-2.6-sunburst' => 'OpenAI GPT Image 2.6 Sunburst',
        'qwen/qwen-image-2.1-pro' => 'Qwen Image 2.1 Pro',
    ];

    private const MAX_SECONDS = 120.0;
    private const MAX_BYTES = 24 * 1024 * 1024;
    private const NO_TEXT_SUFFIX = ' High-craft studio lighting, crisp composition, strictly NO text, NO letters, NO words, NO numbers, NO captions, NO watermarks anywhere in the image.';

    public function __construct(
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        #[Inject('option.openrouter.api_key')]
        private ?string $openRouterKey = null,
        #[Inject('option.openai.api_key')]
        private ?string $openAiKey = null,
        #[Inject('option.openrouter.image_model')]
        private ?string $openRouterImageModel = null,
        #[Inject('option.openai.image_model')]
        private ?string $openAiImageModel = null,
        private string $openRouterUrl = 'https://openrouter.ai/api',
        private string $openAiUrl = 'https://api.openai.com',
    ) {
    }

    public function isConfigured(): bool
    {
        return trim((string) $this->openRouterKey) !== '' || trim((string) $this->openAiKey) !== '';
    }

    public function configuredModel(): string
    {
        $configured = trim((string) $this->openRouterImageModel);
        if ($configured !== '' && !str_contains(strtolower($configured), 'recraft') && !str_contains(strtolower($configured), 'vector')) {
            return $configured;
        }

        return self::OPENROUTER_DEFAULT_MODEL;
    }

    /**
     * Generates a single high-craft raster image (PNG/JPEG/WebP).
     *
     * @return array{bytes:string,mime:string,ext:string,provider:string,model:string}
     */
    public function generate(
        string $prompt,
        string $aspect = '16:9',
        ?string $model = null,
    ): array {
        $cleanPrompt = trim($prompt) . self::NO_TEXT_SUFFIX;
        $hasOr = trim((string) $this->openRouterKey) !== '';
        $hasOai = trim((string) $this->openAiKey) !== '';
        if (!$hasOr && !$hasOai) {
            throw new RuntimeException("Aucun fournisseur de génération d'images (OpenRouter ou OpenAI) n'est configuré.");
        }

        if ($hasOr) {
            $orModel = trim((string) $model) ?: $this->configuredModel();
            try {
                return $this->viaOpenRouterImages($cleanPrompt, $aspect, $orModel);
            } catch (Throwable $e) {
                if (!$hasOai) {
                    throw $e;
                }
            }
        }

        return $this->viaOpenAi($cleanPrompt, $aspect);
    }

    /**
     * Calls OpenRouter's dedicated `/api/v1/images` endpoint.
     *
     * @return array{bytes:string,mime:string,ext:string,provider:string,model:string}
     */
    private function viaOpenRouterImages(string $prompt, string $aspect, string $modelKey): array
    {
        $ratio = in_array($aspect, ['16:9', '1:1', '3:4', '4:3', '9:16'], true) ? $aspect : '16:9';
        $payload = json_encode([
            'model' => $modelKey,
            'prompt' => $prompt,
            'aspect_ratio' => $ratio,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $request = $this->requests->createRequest('POST', $this->openRouterUrl . '/v1/images')
            ->withHeader('Authorization', 'Bearer ' . trim((string) $this->openRouterKey))
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Title', 'Agent-Formation')
            ->withBody($this->streams->createStream($payload));

        $response = $this->client($this->openRouterUrl)->sendRequest($request);
        $raw = (string) $response->getBody();
        if ($response->getStatusCode() !== 200) {
            $err = json_decode($raw, true)['error']['message'] ?? '';
            throw new RuntimeException("OpenRouter image ({$modelKey}) a répondu " . $response->getStatusCode() . ($err !== '' ? " : {$err}" : '.'));
        }
        $data = json_decode($raw, true);
        $item = is_array($data) ? ($data['data'][0] ?? null) : null;
        if (!is_array($item)) {
            throw new RuntimeException("OpenRouter n'a renvoyé aucune image.");
        }

        $bytes = null;
        if (is_string($item['b64_json'] ?? null) && $item['b64_json'] !== '') {
            $decoded = base64_decode($item['b64_json'], true);
            if ($decoded !== false) {
                $bytes = $decoded;
            }
        } elseif (is_string($item['url'] ?? null) && $item['url'] !== '') {
            if (str_starts_with($item['url'], 'data:image/')) {
                [$bytes] = $this->decodeDataUri($item['url']);
            } else {
                $dl = $this->client($item['url'])->sendRequest($this->requests->createRequest('GET', $item['url']));
                if ($dl->getStatusCode() >= 200 && $dl->getStatusCode() < 300) {
                    $bytes = (string) $dl->getBody();
                }
            }
        }

        if (!is_string($bytes) || strlen($bytes) < 200) {
            throw new RuntimeException('Image OpenRouter corrompue ou vide.');
        }

        [$mime, $ext] = self::detectImageFormat($bytes);

        return ['bytes' => $bytes, 'mime' => $mime, 'ext' => $ext, 'provider' => 'openrouter', 'model' => $modelKey];
    }

    /** @return array{bytes:string,mime:string,ext:string,provider:string,model:string} */
    private function viaOpenAi(string $prompt, string $aspect): array
    {
        $modelKey = trim((string) $this->openAiImageModel) ?: self::OPENAI_DEFAULT_MODEL;
        $size = match ($aspect) {
            '1:1' => '1024x1024',
            '3:4', '9:16' => '1024x1536',
            default => '1536x1024',
        };

        $payload = json_encode([
            'model' => $modelKey,
            'prompt' => $prompt,
            'size' => $size,
            'quality' => 'medium',
            'output_format' => 'png',
            'background' => 'opaque',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $request = $this->requests->createRequest('POST', $this->openAiUrl . '/v1/images/generations')
            ->withHeader('Authorization', 'Bearer ' . trim((string) $this->openAiKey))
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streams->createStream($payload));

        $response = $this->client($this->openAiUrl)->sendRequest($request);
        $raw = (string) $response->getBody();
        if ($response->getStatusCode() !== 200) {
            $err = json_decode($raw, true)['error']['message'] ?? '';
            throw new RuntimeException('OpenAI image a répondu ' . $response->getStatusCode() . ($err !== '' ? " : {$err}" : '.'));
        }
        $data = json_decode($raw, true);
        $b64 = is_array($data) ? ($data['data'][0]['b64_json'] ?? null) : null;
        if (!is_string($b64) || $b64 === '') {
            throw new RuntimeException("OpenAI n'a renvoyé aucune image.");
        }
        $bytes = base64_decode($b64, true);
        if ($bytes === false || strlen($bytes) < 200) {
            throw new RuntimeException('Image OpenAI corrompue.');
        }

        [$mime, $ext] = self::detectImageFormat($bytes);

        return ['bytes' => $bytes, 'mime' => $mime, 'ext' => $ext, 'provider' => 'openai', 'model' => $modelKey];
    }

    /** @return array{0:string,1:string} */
    public static function detectImageFormat(string $bytes): array
    {
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return ['image/jpeg', 'jpg'];
        }
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return ['image/webp', 'webp'];
        }

        return ['image/png', 'png'];
    }

    private function client(string $url): GuardedClientInterface
    {
        $http = str_starts_with($url, 'https://') ? $this->http->withHttpsOnly() : $this->http;

        return $http
            ->withMaxBytes(self::MAX_BYTES)
            ->withMaxDuration(self::MAX_SECONDS)
            ->withIdleTimeout(self::MAX_SECONDS);
    }

    /** @return array{0:string,1:string} */
    private function decodeDataUri(string $uri): array
    {
        if (preg_match('/\Adata:(image\/[a-z0-9.+-]+);base64,(.+)\z/is', $uri, $m) !== 1) {
            throw new RuntimeException('Format image data URI invalide.');
        }
        $bytes = base64_decode($m[2], true);
        if ($bytes === false || strlen($bytes) < 200) {
            throw new RuntimeException('Image base64 invalide.');
        }

        return [$bytes, strtolower($m[1])];
    }
}
