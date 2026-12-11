<?php

declare(strict_types=1);

namespace Agent\Infrastructure;

use Billing\Application\Services\CreditMeter;
use Easy\Container\Attributes\Inject;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Throwable;
use User\Domain\Entities\UserEntity;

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

    public const MAX_REFERENCES = 6;
    /** What every image model draws: used when the list of a model cannot be read. */
    private const COMMON_ASPECTS = ['16:9', '1:1', '3:4', '4:3', '9:16'];
    private const ASPECT = '/\A(\d+(?:\.\d+)?):(\d+(?:\.\d+)?)\z/';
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
        private ?CreditMeter $meter = null,
    ) {
    }

    /** @var array<string,list<string>> the formats of each OpenRouter model, once read */
    private array $aspects = [];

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
     * `$references` are images the new one must match (a character sheet, a prop): the film studio sends them so a
     * character stays the same from one drawing to the next. `$raw` sends the prompt as written, for a caller whose
     * prompt already says the whole look (the film library): no studio-lighting, no-text suffix.
     *
     * @param list<array{bytes:string,mime:string}> $references
     * @return array{bytes:string,mime:string,ext:string,provider:string,model:string}
     */
    public function generate(
        string $prompt,
        string $aspect = '16:9',
        ?string $model = null,
        array $references = [],
        bool $raw = false,
        ?UserEntity $by = null,
    ): array {
        $cleanPrompt = trim($prompt) . ($raw ? '' : self::NO_TEXT_SUFFIX);
        $references = array_map(
            static fn(array $r): string => 'data:' . $r['mime'] . ';base64,' . base64_encode($r['bytes']),
            array_slice($references, 0, self::MAX_REFERENCES),
        );
        $hasOr = trim((string) $this->openRouterKey) !== '';
        $hasOai = trim((string) $this->openAiKey) !== '';
        if (!$hasOr && !$hasOai) {
            throw new RuntimeException("Aucun fournisseur de génération d'images (OpenRouter ou OpenAI) n'est configuré.");
        }

        if ($hasOr) {
            $orModel = trim((string) $model) ?: $this->configuredModel();
            try {
                return $this->viaOpenRouterImages($cleanPrompt, $aspect, $orModel, $references, $by);
            } catch (Throwable $e) {
                if (!$hasOai) {
                    throw $e;
                }
            }
        }

        return $this->viaOpenAi($cleanPrompt, $aspect, $references, $by);
    }

    /**
     * Calls OpenRouter's dedicated `/api/v1/images` endpoint.
     *
     * @param list<string> $references data URIs
     * @return array{bytes:string,mime:string,ext:string,provider:string,model:string}
     */
    private function viaOpenRouterImages(string $prompt, string $aspect, string $modelKey, array $references = [], ?UserEntity $by = null): array
    {
        $ratio = self::nearestAspect($aspect, $this->supportedAspects($modelKey));
        $payload = json_encode([
            'model' => $modelKey,
            'prompt' => $prompt,
            'aspect_ratio' => $ratio,
        ] + ($references === [] ? [] : [
            'input_references' => array_map(static fn(string $uri): array => ['type' => 'image_url', 'image_url' => ['url' => $uri]], $references),
        ]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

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
        // Crédit unifié: the price OpenRouter billed for this image; when it says none, the price of one image the
        // founder set (decided on 10/12): an image made is never free.
        $cost = $data['usage']['cost'] ?? null;
        $line = is_numeric($cost) ? ['real:image' => (float) $cost] : ['openai/gpt-image:image' => 1];
        $this->meter?->charge('media', $line, $modelKey, null, $by);

        return ['bytes' => $bytes, 'mime' => $mime, 'ext' => $ext, 'provider' => 'openrouter', 'model' => $modelKey];
    }

    /**
     * @param list<string> $references data URIs; with them, the edits endpoint, which draws from input images
     * @return array{bytes:string,mime:string,ext:string,provider:string,model:string}
     */
    private function viaOpenAi(string $prompt, string $aspect, array $references = [], ?UserEntity $by = null): array
    {
        $modelKey = trim((string) $this->openAiImageModel) ?: self::OPENAI_DEFAULT_MODEL;
        $size = match (true) {
            $aspect === '1:1' => '1024x1024',
            in_array($aspect, ['3:4', '9:16'], true) => '1024x1536',
            in_array($aspect, ['16:9', '4:3'], true) || self::ratio($aspect) === null => '1536x1024',
            // Any other format (21:9, 2.35:1, 3:2…): its exact size, as the model accepts it.
            default => self::exactSize((float) self::ratio($aspect)),
        };

        $payload = json_encode([
            'model' => $modelKey,
            'prompt' => $prompt,
            'size' => $size,
            'quality' => 'medium',
            'output_format' => 'png',
            'background' => 'opaque',
        ] + ($references === [] ? [] : [
            'images' => array_map(static fn(string $uri): array => ['image_url' => $uri], $references),
        ]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $request = $this->requests->createRequest('POST', $this->openAiUrl . ($references === [] ? '/v1/images/generations' : '/v1/images/edits'))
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
        // Crédit unifié: OpenAI does not say its price; the founder sets the price of one image.
        $this->meter?->charge('media', ['openai/gpt-image:image' => 1], $modelKey, null, $by);

        return ['bytes' => $bytes, 'mime' => $mime, 'ext' => $ext, 'provider' => 'openai', 'model' => $modelKey];
    }

    /** `21:9` or `2.35:1` as a number; null for anything else. */
    private static function ratio(string $aspect): ?float
    {
        return preg_match(self::ASPECT, $aspect, $m) === 1 && (float) $m[1] > 0 && (float) $m[2] > 0 ? (float) $m[1] / (float) $m[2] : null;
    }

    /**
     * The format a model draws that is nearest to the one asked: the one asked when the model has it.
     *
     * @param list<string> $known
     */
    public static function nearestAspect(string $asked, array $known): string
    {
        $wanted = self::ratio($asked) ?? 16 / 9;
        $best = '16:9';
        $gap = INF;
        foreach ($known as $name) {
            $ratio = self::ratio($name);
            if ($ratio !== null && abs(log($ratio / $wanted)) < $gap) {
                [$best, $gap] = [$name, abs(log($ratio / $wanted))];
            }
        }

        return $best;
    }

    /** About 1.5 megapixels at this ratio, each side a multiple of 16, between 1:3 and 3:1 (what OpenAI accepts). */
    public static function exactSize(float $ratio): string
    {
        $ratio = max(1 / 3, min(3.0, $ratio));
        $height = max(16, (int) round(sqrt(1_500_000 / $ratio) / 16) * 16);

        return ((int) round($height * $ratio / 16) * 16) . 'x' . $height;
    }

    /**
     * The formats the OpenRouter model draws, read once from its public list of image models.
     *
     * @return list<string>
     */
    private function supportedAspects(string $modelKey): array
    {
        if (isset($this->aspects[$modelKey])) {
            return $this->aspects[$modelKey];
        }
        $found = [];
        try {
            $url = $this->openRouterUrl . '/v1/images/models';
            $listed = json_decode((string) $this->client($url)->sendRequest($this->requests->createRequest('GET', $url))->getBody(), true);
            foreach (is_array($listed['data'] ?? null) ? $listed['data'] : [] as $model) {
                if (is_array($model) && ($model['id'] ?? null) === $modelKey) {
                    $values = $model['supported_parameters']['aspect_ratio']['values'] ?? [];
                    $found = array_values(array_filter(is_array($values) ? $values : [], static fn(mixed $v): bool => is_string($v) && self::ratio($v) !== null));
                }
            }
        } catch (Throwable) {
            // The list is a comfort: without it, the common formats.
        }

        return $this->aspects[$modelKey] = $found !== [] ? $found : self::COMMON_ASPECTS;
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
