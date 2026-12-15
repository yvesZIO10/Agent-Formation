<?php

declare(strict_types=1);

namespace Ai\Infrastructure\VideoVision;

use Agent\Infrastructure\ClaudeRelay;
use Ai\Application\VideoVision\VideoVisionDriverInterface;
use Ai\Application\VideoVision\VideoVisionPrompts;
use Ai\Application\VideoVision\VideoVisionRequest;
use Ai\Application\VideoVision\VideoVisionResult;
use RuntimeException;
use Throwable;

/**
 * Anthropic Claude video vision driver (future-proof for native Claude video + works today via
 * 2-pass multi-frame visual sampling + Whisper transcript with Anthropic native structured JSON output).
 */
class AnthropicVideoDriver implements VideoVisionDriverInterface
{
    public const DEFAULT_MODEL = 'claude-sonnet-5-5';

    public function __construct(
        private ClaudeRelay $relay,
        private FfmpegVideoInspector $inspector,
    ) {
    }

    public function provider(): string
    {
        return 'anthropic';
    }

    public function isConfigured(): bool
    {
        return $this->relay->isConfigured(openRouter: false);
    }

    public function supportsNativeAudio(): bool
    {
        return false;
    }

    public function supportsPersistentMode(): bool
    {
        return false;
    }

    public function start(VideoVisionRequest $request): VideoVisionResult
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('La clé API Anthropic (Claude) n’est pas configurée dans l’administration.');
        }

        $model = trim($request->model) ?: self::DEFAULT_MODEL;
        $duration = (float) ($request->facts['duration'] ?? 60.0);

        // Pass 1: evenly distributed overview frames across the full video + Whisper transcript.
        $frames = $this->inspector->extractFrames($request->localPath, 0.0, max(1.0, $duration), 1.0, 16, 1024);
        if ($frames === []) {
            throw new RuntimeException('Aucune image n’a pu être extraite de cette vidéo.');
        }

        $prompt = VideoVisionPrompts::buildPrompt($request, nativeAudio: false);
        $content = [['type' => 'text', 'text' => $prompt]];
        foreach ($frames as $frame) {
            $content[] = ['type' => 'text', 'text' => 'Image à ' . VideoVisionPrompts::msToClock($frame['at_ms']) . " ({$frame['at_ms']}ms)"];
            $content[] = [
                'type' => 'image',
                'source' => ['type' => 'base64', 'media_type' => $frame['mime'], 'data' => $frame['base64']],
            ];
        }

        $pass1 = $this->callClaude($model, $content, $request->mode !== 'reference' ? VideoVisionPrompts::jsonSchema($request->mode) : null);
        $usage = $pass1['usage'];

        if ($request->mode === 'reference') {
            return new VideoVisionResult(
                status: VideoVisionResult::STATUS_COMPLETED,
                structured: null,
                markdown: $pass1['text'],
                usage: $usage,
                progressLabel: 'Fiche de référence terminée.',
            );
        }

        $structured = OpenAiResponsesVideoDriver::decodeJson($pass1['text']);

        // Pass 2: zoom into HD keyframes at every detected `key_moment_ms` to refine fine gestures & [x, y] targets.
        if ($structured !== null && $request->mode === 'training' && is_array($structured['steps'] ?? null) && $duration >= 12.0) {
            try {
                $zoomContent = [[
                    'type' => 'text',
                    'text' => "Passe 2 (zoom HD sur les instants clés) : affine `gesture_detail`, `visual_check`, `warnings` et les coordonnées `[x, y]` de `annotation_targets` sur la base de ces images haute définition, et renvoie le JSON complet mis à jour.\n\n"
                        . json_encode($structured, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ]];
                $added = 0;
                foreach (array_slice($structured['steps'], 0, 10) as $step) {
                    if (!is_array($step) || $added >= 10) {
                        break;
                    }
                    $atMs = (int) ($step['key_moment_ms'] ?? $step['start_ms'] ?? 0);
                    $jpeg = $this->inspector->extractSingleFrame($request->localPath, $atMs, 1280);
                    if ($jpeg !== null) {
                        $added++;
                        $zoomContent[] = ['type' => 'text', 'text' => sprintf('Étape %d à %s (%dms)', (int) ($step['step_no'] ?? $added), VideoVisionPrompts::msToClock($atMs), $atMs)];
                        $zoomContent[] = [
                            'type' => 'image',
                            'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => base64_encode($jpeg)],
                        ];
                    }
                }
                if ($added > 0) {
                    $pass2 = $this->callClaude($model, $zoomContent, VideoVisionPrompts::jsonSchema($request->mode));
                    $usage['input_tokens'] += $pass2['usage']['input_tokens'];
                    $usage['cached_tokens'] += $pass2['usage']['cached_tokens'];
                    $usage['output_tokens'] += $pass2['usage']['output_tokens'];
                    $refined = OpenAiResponsesVideoDriver::decodeJson($pass2['text']);
                    if ($refined !== null && is_array($refined['steps'] ?? null)) {
                        $structured = $refined;
                    }
                }
            } catch (Throwable) {
                // Keep Pass 1 result.
            }
        }

        $markdown = $structured !== null
            ? VideoVisionPrompts::renderMarkdown($structured, $request->mode)
            : $pass1['text'];

        return new VideoVisionResult(
            status: VideoVisionResult::STATUS_COMPLETED,
            structured: $structured,
            markdown: $markdown,
            usage: $usage,
            progressLabel: 'Analyse vidéo terminée.',
        );
    }

    public function poll(string $responseId, VideoVisionRequest $request): VideoVisionResult
    {
        throw new RuntimeException('Le pilote Anthropic exécute le visionnage en mode synchrone.');
    }

    public function cleanup(?string $providerFileId): void
    {
        // Nothing stored remotely on Anthropic.
    }

    /**
     * @param list<array<string,mixed>> $content
     * @param array<string,mixed>|null $schema
     * @return array{text:string,usage:array{input_tokens:int,cached_tokens:int,output_tokens:int,cost_usd:?float}}
     */
    private function callClaude(string $model, array $content, ?array $schema): array
    {
        $body = [
            'model' => $model,
            'max_tokens' => 16000,
            'messages' => [['role' => 'user', 'content' => $content]],
        ];
        if ($schema !== null) {
            $body['output_config'] = ['format' => ['type' => 'json_schema', 'schema' => $schema]];
        }

        // Note: ClaudeRelay::send meters tokens automatically when called inside a workspace request scope;
        // for background/cron runs without WorkspaceScope, VideoVisionEngine also handles explicit charging.
        $response = $this->relay->send(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), [], openRouter: false);
        $data = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !is_array($data)) {
            $err = is_array($data) ? (string) ($data['error']['message'] ?? '') : '';
            throw new RuntimeException('Le moteur Claude a répondu ' . $response->getStatusCode() . ($err !== '' ? ' : ' . mb_substr($err, 0, 200) : '.'));
        }

        $parts = [];
        foreach ((array) ($data['content'] ?? []) as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
                $parts[] = $block['text'];
            }
        }
        $u = is_array($data['usage'] ?? null) ? $data['usage'] : [];

        return [
            'text' => trim(implode('', $parts)),
            'usage' => [
                'input_tokens' => (int) ($u['input_tokens'] ?? 0),
                'cached_tokens' => (int) ($u['cache_read_input_tokens'] ?? 0),
                'output_tokens' => (int) ($u['output_tokens'] ?? 0),
                'cost_usd' => null,
            ],
        ];
    }
}
