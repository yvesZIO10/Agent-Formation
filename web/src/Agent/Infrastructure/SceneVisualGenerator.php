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
 * Generates custom scene visuals (native SVG vectors via OpenRouter Recraft v4.1 Vector,
 * or raster illustrations via OpenRouter / OpenAI gpt-image-2.6-sunburst) for HyperFrames lessons.
 */
class SceneVisualGenerator
{
    public const OPENROUTER_VECTOR_PRO_MODEL = 'recraft/recraft-v4.1-pro-vector';
    public const OPENROUTER_VECTOR_MODEL = 'recraft/recraft-v4.1-vector';
    public const OPENROUTER_RASTER_PRO_MODEL = 'recraft/recraft-v4.1-pro';
    public const OPENROUTER_DEFAULT_MODEL = 'recraft/recraft-v4.1-pro-vector';
    public const OPENAI_DEFAULT_MODEL = 'gpt-image-2.6-sunburst';
    private const MAX_SECONDS = 120.0;
    private const MAX_BYTES = 20 * 1024 * 1024;
    private const NO_TEXT_SUFFIX = ' Strictly NO text, NO letters, NO words, NO numbers, NO captions, NO watermarks anywhere in the artwork.';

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

    public function supportsVector(): bool
    {
        return trim((string) $this->openRouterKey) !== '';
    }

    /**
     * Generates a single visual asset (native SVG vector or PNG raster).
     *
     * @return array{bytes:string,mime:string,ext:string,provider:string,model:string}
     */
    public function generate(
        string $prompt,
        string $aspect = '1:1',
        bool $transparent = true,
        ?string $referencePng = null,
        ?string $model = null,
        string $kind = 'vector',
    ): array {
        $cleanPrompt = trim($prompt) . self::NO_TEXT_SUFFIX;
        $hasOr = trim((string) $this->openRouterKey) !== '';
        $hasOai = trim((string) $this->openAiKey) !== '';
        if (!$hasOr && !$hasOai) {
            throw new RuntimeException("Aucun fournisseur de génération de visuels (OpenRouter ou OpenAI) n'est configuré.");
        }

        // Vector SVG path via OpenRouter Recraft v4.1 Pro Vector / Vector (clean, crisp, zero dark halos, infinitely scalable!)
        if (in_array($kind, ['vector', 'vector_pro'], true) && $hasOr) {
            $vecModel = trim((string) $model) ?: $this->configuredVectorModel($kind === 'vector_pro');

            return $this->viaOpenRouterImages($cleanPrompt, $aspect, $transparent, $vecModel);
        }

        // High-craft raster (editorial illustration, painted, studio photo, 3D) via Recraft v4.1 Pro on OpenRouter
        if ($kind === 'raster_pro' && $hasOr && !$transparent && $referencePng === null) {
            $proModel = trim((string) $model) ?: self::OPENROUTER_RASTER_PRO_MODEL;

            return $this->viaOpenRouterImages($cleanPrompt, $aspect, false, $proModel);
        }

        // Raster with native alpha transparency prefers OpenAI gpt-image-2.6-sunburst when available
        if ($transparent && $hasOai && !in_array($kind, ['vector', 'vector_pro'], true)) {
            return $this->viaOpenAi($cleanPrompt, $aspect, true, $referencePng);
        }

        if ($hasOr) {
            $orModel = trim((string) $model) ?: (trim((string) $this->openRouterImageModel) ?: self::OPENROUTER_DEFAULT_MODEL);
            try {
                if (str_contains(strtolower($orModel), 'recraft') || str_contains(strtolower($orModel), 'vector') || $referencePng === null) {
                    return $this->viaOpenRouterImages($cleanPrompt, $aspect, $transparent, $orModel);
                }

                return $this->viaOpenRouterChat($cleanPrompt, $aspect, $referencePng, $orModel);
            } catch (Throwable $e) {
                if (!$hasOai) {
                    throw $e;
                }
            }
        }

        return $this->viaOpenAi($cleanPrompt, $aspect, $transparent, $referencePng);
    }

    private function configuredVectorModel(bool $pro = true): string
    {
        $configured = trim((string) $this->openRouterImageModel);
        if ($configured !== '' && (str_contains(strtolower($configured), 'vector') || str_contains(strtolower($configured), 'svg'))) {
            return $configured;
        }

        return $pro ? self::OPENROUTER_VECTOR_PRO_MODEL : self::OPENROUTER_VECTOR_MODEL;
    }

    /**
     * Calls OpenRouter's dedicated `/api/v1/images` endpoint (supports `recraft/recraft-v4.1-vector` native SVG
     * as well as raster models).
     *
     * @return array{bytes:string,mime:string,ext:string,provider:string,model:string}
     */
    private function viaOpenRouterImages(string $prompt, string $aspect, bool $transparent, string $modelKey): array
    {
        $ratio = in_array($aspect, ['16:9', '1:1', '3:4', '4:3'], true) ? $aspect : '1:1';
        $finalPrompt = $transparent && str_contains(strtolower($modelKey), 'vector')
            ? $prompt . ' Clean isolated vector illustration centered on pure plain white background, sharp crisp edges, no drop shadow box, no frame.'
            : $prompt;

        $payload = json_encode([
            'model' => $modelKey,
            'prompt' => $finalPrompt,
            'aspect_ratio' => $ratio,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $request = $this->requests->createRequest('POST', $this->openRouterUrl . '/v1/images')
            ->withHeader('Authorization', 'Bearer ' . trim((string) $this->openRouterKey))
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streams->createStream($payload));

        $response = $this->client($this->openRouterUrl)->sendRequest($request);
        $raw = (string) $response->getBody();
        if ($response->getStatusCode() !== 200) {
            $err = json_decode($raw, true)['error']['message'] ?? '';
            throw new RuntimeException('OpenRouter images a répondu ' . $response->getStatusCode() . ($err !== '' ? " : {$err}" : '.'));
        }
        $data = json_decode($raw, true);
        $item = is_array($data) ? ($data['data'][0] ?? null) : null;
        if (!is_array($item)) {
            throw new RuntimeException("OpenRouter n'a renvoyé aucun visuel.");
        }

        $b64 = $item['b64_json'] ?? null;
        if (!is_string($b64) || $b64 === '') {
            throw new RuntimeException("OpenRouter n'a renvoyé aucune donnée b64_json.");
        }
        $bytes = base64_decode($b64, true);
        if ($bytes === false || strlen($bytes) < 50) {
            throw new RuntimeException('Visuel OpenRouter corrompu.');
        }

        $trimmed = ltrim($bytes);
        if (str_starts_with($trimmed, '<svg') || str_starts_with($trimmed, '<?xml')) {
            $cleanSvg = self::sanitizeSvg($trimmed, $transparent);

            return ['bytes' => $cleanSvg, 'mime' => 'image/svg+xml', 'ext' => 'svg', 'provider' => 'openrouter', 'model' => $modelKey];
        }

        return ['bytes' => $bytes, 'mime' => 'image/png', 'ext' => 'png', 'provider' => 'openrouter', 'model' => $modelKey];
    }

    /**
     * Fallback multimodal Chat Completions endpoint on OpenRouter (for models that use `modalities: ["image", "text"]`).
     *
     * @return array{bytes:string,mime:string,ext:string,provider:string,model:string}
     */
    private function viaOpenRouterChat(string $prompt, string $aspect, ?string $referencePng, string $modelKey): array
    {
        $ratio = in_array($aspect, ['16:9', '1:1', '3:4', '4:3'], true) ? $aspect : '1:1';
        $content = $referencePng !== null
            ? [
                ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,' . base64_encode($referencePng)]],
                ['type' => 'text', 'text' => 'Keep the exact same character identity, visual style, and proportions as the reference image. ' . $prompt],
            ]
            : $prompt;

        $payload = json_encode([
            'model' => $modelKey,
            'messages' => [['role' => 'user', 'content' => $content]],
            'modalities' => ['image', 'text'],
            'image_config' => ['aspect_ratio' => $ratio],
            'provider' => ['data_collection' => 'deny'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $request = $this->requests->createRequest('POST', $this->openRouterUrl . '/v1/chat/completions')
            ->withHeader('Authorization', 'Bearer ' . trim((string) $this->openRouterKey))
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streams->createStream($payload));

        $response = $this->client($this->openRouterUrl)->sendRequest($request);
        $raw = (string) $response->getBody();
        if ($response->getStatusCode() !== 200) {
            $err = json_decode($raw, true)['error']['message'] ?? '';
            throw new RuntimeException('OpenRouter image a répondu ' . $response->getStatusCode() . ($err !== '' ? " : {$err}" : '.'));
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new RuntimeException('Réponse OpenRouter image illisible.');
        }

        $dataUri = $this->extractOpenRouterImage($data);
        if ($dataUri === null) {
            throw new RuntimeException("OpenRouter n'a renvoyé aucune image.");
        }
        [$bytes, $mime] = $this->decodeDataUri($dataUri);

        return ['bytes' => $bytes, 'mime' => $mime, 'ext' => $mime === 'image/svg+xml' ? 'svg' : 'png', 'provider' => 'openrouter', 'model' => $modelKey];
    }

    /** @return array{bytes:string,mime:string,ext:string,provider:string,model:string} */
    private function viaOpenAi(string $prompt, string $aspect, bool $transparent, ?string $referencePng): array
    {
        $modelKey = trim((string) $this->openAiImageModel) ?: self::OPENAI_DEFAULT_MODEL;
        $size = match ($aspect) {
            '1:1' => '1024x1024',
            '3:4' => '1024x1536',
            default => '1536x1024',
        };
        $bg = $transparent ? 'transparent' : 'opaque';

        if ($referencePng !== null) {
            $boundary = '----AgFormImg' . bin2hex(random_bytes(12));
            $fields = [
                'model' => $modelKey,
                'prompt' => 'Keep the exact same character identity, clothing, lighting and artistic style as the reference image. ' . $prompt,
                'size' => $size,
                'quality' => 'medium',
                'output_format' => 'png',
                'background' => $bg,
            ];
            $body = '';
            foreach ($fields as $name => $val) {
                $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$val}\r\n";
            }
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"image\"; filename=\"ref.png\"\r\nContent-Type: image/png\r\n\r\n{$referencePng}\r\n";
            $body .= "--{$boundary}--\r\n";

            $request = $this->requests->createRequest('POST', $this->openAiUrl . '/v1/images/edits')
                ->withHeader('Authorization', 'Bearer ' . trim((string) $this->openAiKey))
                ->withHeader('Content-Type', 'multipart/form-data; boundary=' . $boundary)
                ->withBody($this->streams->createStream($body));
        } else {
            $payload = json_encode([
                'model' => $modelKey,
                'prompt' => $prompt,
                'size' => $size,
                'quality' => 'medium',
                'output_format' => 'png',
                'background' => $bg,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

            $request = $this->requests->createRequest('POST', $this->openAiUrl . '/v1/images/generations')
                ->withHeader('Authorization', 'Bearer ' . trim((string) $this->openAiKey))
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streams->createStream($payload));
        }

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
        if ($bytes === false || strlen($bytes) < 100) {
            throw new RuntimeException('Image OpenAI corrompue.');
        }

        return ['bytes' => $bytes, 'mime' => 'image/png', 'ext' => 'png', 'provider' => 'openai', 'model' => $modelKey];
    }

    /**
     * Cleans an AI-generated SVG for offline HyperFrames rendering:
     * removes heavy C2PA metadata, strips scripts/event handlers/external URLs,
     * fixes preserveAspectRatio, and optionally removes a full-canvas solid background rect/path.
     */
    public static function sanitizeSvg(string $svg, bool $stripBackground = true): string
    {
        $svg = (string) preg_replace('#<metadata\b[^>]*>.*?</metadata>#is', '', $svg);
        $svg = (string) preg_replace('#<script\b[^>]*>.*?</script>#is', '', $svg);
        $svg = (string) preg_replace('#\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\')#i', '', $svg);
        $svg = (string) preg_replace('#preserveAspectRatio\s*=\s*"none"#i', 'preserveAspectRatio="xMidYMid meet"', $svg);
        if ($stripBackground) {
            // Recraft SVGs often start with a full-canvas background rect or path (e.g. M0 0 ... 2048 2048 Z).
            $svg = (string) preg_replace(
                '#(<svg\b[^>]*>\s*)(?:<rect\b[^>]*(?:width="100%"|width="2048"|width="1024")[^>]*(?:height="100%"|height="2048"|height="1024")[^>]*/>\s*|<path\b[^>]*\bd="M0[, ]0\s*(?:C[^"]*?|L[^"]*?|H2048[^"]*?|h2048[^"]*?)Z"[^>]*/>\s*)#is',
                '$1',
                $svg,
                1,
            );
        }

        return trim($svg);
    }

    private function client(string $url): GuardedClientInterface
    {
        $http = str_starts_with($url, 'https://') ? $this->http->withHttpsOnly() : $this->http;

        return $http
            ->withMaxBytes(self::MAX_BYTES)
            ->withMaxDuration(self::MAX_SECONDS)
            ->withIdleTimeout(self::MAX_SECONDS);
    }

    /** @param array<string,mixed> $data */
    private function extractOpenRouterImage(array $data): ?string
    {
        $msg = $data['choices'][0]['message'] ?? null;
        if (!is_array($msg)) {
            return null;
        }
        foreach (is_array($msg['images'] ?? null) ? $msg['images'] : [] as $img) {
            $url = is_array($img) ? ($img['image_url']['url'] ?? $img['url'] ?? null) : null;
            if (is_string($url) && str_starts_with($url, 'data:image/')) {
                return $url;
            }
        }
        if (is_array($msg['content'] ?? null)) {
            foreach ($msg['content'] as $part) {
                if (!is_array($part)) {
                    continue;
                }
                $url = $part['image_url']['url'] ?? $part['url'] ?? null;
                if (is_string($url) && str_starts_with($url, 'data:image/')) {
                    return $url;
                }
            }
        }

        return null;
    }

    /** @return array{0:string,1:string} */
    private function decodeDataUri(string $uri): array
    {
        if (preg_match('/\Adata:(image\/[a-z0-9.+-]+);base64,(.+)\z/is', $uri, $m) !== 1) {
            throw new RuntimeException('Format image data URI invalide.');
        }
        $bytes = base64_decode($m[2], true);
        if ($bytes === false || strlen($bytes) < 100) {
            throw new RuntimeException('Image base64 invalide.');
        }

        return [$bytes, strtolower($m[1])];
    }
}
