<?php

declare(strict_types=1);

namespace Ai\Infrastructure\VideoVision;

use Ai\Application\VideoVision\VideoVisionDriverInterface;
use Ai\Application\VideoVision\VideoVisionPrompts;
use Ai\Application\VideoVision\VideoVisionRequest;
use Ai\Application\VideoVision\VideoVisionResult;
use Easy\Container\Attributes\Inject;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Throwable;

/**
 * OpenRouter multimodal video vision driver (works with Gemini Neon, Qwen VL, GPT-6.3 via OpenRouter, etc.).
 * Enhances single-pass video reading with an automatic 2-pass temporal zoom in `training` mode:
 * Pass 1 watches the lightened video (with audio); Pass 2 extracts HD close-up frames at each `key_moment_ms`
 * so fine hand/tool gestures and [x, y] annotation targets are crisp and accurate.
 */
class OpenRouterVideoDriver implements VideoVisionDriverInterface
{
    private const TIMEOUT = 420;

    public function __construct(
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        private FfmpegVideoInspector $inspector,
        #[Inject('option.openrouter.api_key')]
        private ?string $apiKey = null,
        private string $baseUrl = 'https://openrouter.ai/api',
    ) {
    }

    public function provider(): string
    {
        return 'openrouter';
    }

    public function isConfigured(): bool
    {
        return trim((string) $this->apiKey) !== '';
    }

    public function supportsNativeAudio(): bool
    {
        return true;
    }

    public function supportsPersistentMode(): bool
    {
        return false;
    }

    public function start(VideoVisionRequest $request): VideoVisionResult
    {
        $key = trim((string) $this->apiKey);
        if ($key === '') {
            throw new RuntimeException('La clé API OpenRouter n’est pas configurée dans l’administration.');
        }
        $model = trim($request->model);
        if ($model === '') {
            throw new RuntimeException('Aucun modèle vidéo OpenRouter n’est sélectionné.');
        }

        $light = $this->inspector->transcodeLight($request->localPath, 720, 5);
        try {
            $prompt = VideoVisionPrompts::buildPrompt($request, nativeAudio: true);
            if ($request->mode !== 'reference') {
                $prompt .= "\n\nRéponds STRICTEMENT par un objet JSON valide (sans texte autour ni balises markdown) conforme à ce schéma :\n"
                    . json_encode(VideoVisionPrompts::jsonSchema($request->mode), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }

            $pass1 = $this->callOpenRouter($key, $model, [
                ['type' => 'text', 'text' => $prompt],
                ['type' => 'video_url', 'video_url' => ['url' => 'data:video/mp4;base64,' . base64_encode((string) file_get_contents($light))]],
            ]);
        } finally {
            @unlink($light);
        }

        $totalCost = $pass1['cost_usd'];
        $rawText = $pass1['text'];

        if ($request->mode === 'reference') {
            if (!str_contains($rawText, '## Plans')) {
                throw new RuntimeException('Le modèle de lecture vidéo n’a pas rendu de fiche complète.');
            }

            return new VideoVisionResult(
                status: VideoVisionResult::STATUS_COMPLETED,
                structured: null,
                markdown: $rawText,
                usage: ['input_tokens' => 0, 'cached_tokens' => 0, 'output_tokens' => 0, 'cost_usd' => $totalCost],
                progressLabel: 'Fiche de référence terminée.',
            );
        }

        $structured = OpenAiResponsesVideoDriver::decodeJson($rawText);

        // Pass 2 — Emulated temporal zoom: inspect HD frames around each key moment in training mode.
        if (
            $structured !== null
            && $request->mode === 'training'
            && is_array($structured['steps'] ?? null)
            && count($structured['steps']) > 0
            && ($request->facts['duration'] ?? 0.0) >= 12.0
        ) {
            try {
                $zoomParts = [[
                    'type' => 'text',
                    'text' => "Passe 2 (zoom haute définition) : voici les captures HD extraites aux instants clés que tu as identifiés. "
                        . "Vérifie et affine `gesture_detail`, `visual_check`, `warnings` et les coordonnées normalisées `[x, y]` de `annotation_targets` dans le dossier JSON ci-dessous, puis renvoie le JSON complet mis à jour (JSON strict uniquement, sans markdown).\n\n"
                        . json_encode($structured, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ]];
                $addedFrames = 0;
                foreach (array_slice($structured['steps'], 0, 10) as $step) {
                    if (!is_array($step) || $addedFrames >= 10) {
                        break;
                    }
                    $atMs = (int) ($step['key_moment_ms'] ?? $step['start_ms'] ?? 0);
                    $jpeg = $this->inspector->extractSingleFrame($request->localPath, $atMs, 1280);
                    if ($jpeg !== null) {
                        $addedFrames++;
                        $zoomParts[] = [
                            'type' => 'text',
                            'text' => sprintf('Étape %d — capture HD à %s (%dms)', (int) ($step['step_no'] ?? $addedFrames), VideoVisionPrompts::msToClock($atMs), $atMs),
                        ];
                        $zoomParts[] = [
                            'type' => 'image_url',
                            'image_url' => ['url' => 'data:image/jpeg;base64,' . base64_encode($jpeg)],
                        ];
                    }
                }
                if ($addedFrames > 0) {
                    $pass2 = $this->callOpenRouter($key, $model, $zoomParts);
                    $totalCost = ($totalCost ?? 0.0) + ($pass2['cost_usd'] ?? 0.0);
                    $refined = OpenAiResponsesVideoDriver::decodeJson($pass2['text']);
                    if ($refined !== null && is_array($refined['steps'] ?? null)) {
                        $structured = $refined;
                    }
                }
            } catch (Throwable) {
                // Keep Pass 1 result if Pass 2 zoom fails.
            }
        }

        $markdown = $structured !== null
            ? VideoVisionPrompts::renderMarkdown($structured, $request->mode)
            : $rawText;

        return new VideoVisionResult(
            status: VideoVisionResult::STATUS_COMPLETED,
            structured: $structured,
            markdown: $markdown,
            usage: ['input_tokens' => 0, 'cached_tokens' => 0, 'output_tokens' => 0, 'cost_usd' => $totalCost],
            progressLabel: 'Analyse vidéo terminée.',
        );
    }

    public function poll(string $responseId, VideoVisionRequest $request): VideoVisionResult
    {
        throw new RuntimeException('Le pilote OpenRouter exécute le visionnage en mode synchrone.');
    }

    public function cleanup(?string $providerFileId): void
    {
        // Nothing stored remotely on OpenRouter.
    }

    /**
     * @param list<array<string,mixed>> $content
     * @return array{text:string,cost_usd:?float}
     */
    private function callOpenRouter(string $key, string $model, array $content): array
    {
        $payload = json_encode([
            'model' => $model,
            'messages' => [['role' => 'user', 'content' => $content]],
            'provider' => ['data_collection' => 'deny'],
            'usage' => ['include' => true],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $req = $this->requests->createRequest('POST', rtrim($this->baseUrl, '/') . '/v1/chat/completions')
            ->withHeader('Authorization', 'Bearer ' . $key)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streams->createStream($payload));

        $response = $this->http->withHttpsOnly()
            ->withMaxBytes(32 * 1024 * 1024)
            ->withMaxDuration((float) self::TIMEOUT)
            ->withIdleTimeout((float) self::TIMEOUT)
            ->sendRequest($req);

        $data = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !is_array($data)) {
            $err = is_array($data) ? (string) ($data['error']['message'] ?? '') : '';
            throw new RuntimeException('Le modèle de visionnage OpenRouter a répondu ' . $response->getStatusCode() . ($err !== '' ? ' : ' . mb_substr($err, 0, 200) : '.'));
        }

        $text = trim((string) ($data['choices'][0]['message']['content'] ?? ''));
        $cost = isset($data['usage']['cost']) && is_numeric($data['usage']['cost']) ? (float) $data['usage']['cost'] : null;

        return ['text' => $text, 'cost_usd' => $cost];
    }
}
