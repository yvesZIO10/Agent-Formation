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
 * OpenAI Responses API video vision driver (`gpt-6.3-astra` by default):
 * - Native audio + video comprehension via `video_read` (no Whisper bottleneck).
 * - Supports `execution: "server"` (Files API `purpose=user_data` with immediate DELETE cleanup)
 *   and `execution: "client"` (video stays 100% in DemoBox storage; local ffmpeg fulfills frame/audio calls).
 * - Supports Persistent Mode (`background: true`, `clock` tool, configurable `deadline` up to 24h)
 *   without artificial caps on model reasoning capacity.
 */
class OpenAiResponsesVideoDriver implements VideoVisionDriverInterface
{
    public const DEFAULT_MODEL = 'gpt-6.3-astra';
    private const MAX_CLIENT_TOOL_ROUNDS = 24;
    private const SYNC_TIMEOUT = 420;
    private const UPLOAD_TIMEOUT = 600;

    public function __construct(
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        private FfmpegVideoInspector $inspector,
        #[Inject('option.openai.api_key')]
        private ?string $apiKey = null,
        private string $baseUrl = 'https://api.openai.com',
    ) {
    }

    public function provider(): string
    {
        return 'openai';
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
        return true;
    }

    public function start(VideoVisionRequest $request): VideoVisionResult
    {
        $key = $this->requireKey();
        $execution = $request->execution === 'client' ? 'client' : 'server';
        $model = trim($request->model) ?: self::DEFAULT_MODEL;
        $prompt = VideoVisionPrompts::buildPrompt($request, nativeAudio: true);

        $fileId = null;
        if ($execution === 'server') {
            $fileId = $this->uploadFile($key, $request->localPath, $request->fileName, $request->mimeType);
        }

        try {
            $videoRef = $execution === 'server'
                ? ['type' => 'input_video_reference', 'execution' => 'server', 'file_id' => $fileId]
                : ['type' => 'input_video_reference', 'execution' => 'client', 'video_id' => $request->videoId ?: ('vid_' . bin2hex(random_bytes(8)))];

            $tools = [['type' => 'video_read', 'execution' => $execution]];
            if ($request->persistent) {
                $tools[] = ['type' => 'clock'];
            }

            $payload = [
                'model' => $model,
                'tools' => $tools,
                'input' => [[
                    'role' => 'user',
                    'content' => [
                        $videoRef,
                        ['type' => 'input_text', 'text' => $prompt],
                    ],
                ]],
            ];

            if ($request->mode !== 'reference') {
                $payload['text'] = [
                    'format' => [
                        'type' => 'json_schema',
                        'name' => 'video_vision_dossier',
                        'strict' => true,
                        'schema' => VideoVisionPrompts::jsonSchema($request->mode),
                    ],
                ];
            }

            if ($request->persistent) {
                $payload['background'] = true;
                $payload['store'] = false;
                $deadline = $request->persistentDeadline ?: '24h';
                // OpenAI Responses API: omit `reasoning.effort` when `reasoning.experimental.persistent` is set.
                $payload['reasoning'] = [
                    'experimental' => [
                        'persistent' => [
                            'deadline' => $deadline,
                        ],
                    ],
                ];
            }

            $data = $this->postJson($key, '/v1/responses', $payload, $request->persistent ? 60 : self::SYNC_TIMEOUT);
            $result = $this->interpretResponse($key, $data, $request, $fileId);

            if ($result->isCompleted() && $fileId !== null) {
                $this->cleanup($fileId);
            }

            return $result;
        } catch (Throwable $e) {
            if ($fileId !== null) {
                $this->cleanup($fileId);
            }
            throw $e;
        }
    }

    public function poll(string $responseId, VideoVisionRequest $request): VideoVisionResult
    {
        $key = $this->requireKey();
        $data = $this->getJson($key, '/v1/responses/' . rawurlencode($responseId), 60);

        return $this->interpretResponse($key, $data, $request, null);
    }

    public function cleanup(?string $providerFileId): void
    {
        $fileId = trim((string) $providerFileId);
        $key = trim((string) $this->apiKey);
        if ($fileId === '' || $key === '') {
            return;
        }
        try {
            $req = $this->requests->createRequest('DELETE', rtrim($this->baseUrl, '/') . '/v1/files/' . rawurlencode($fileId))
                ->withHeader('Authorization', 'Bearer ' . $key);
            $this->http->withHttpsOnly()->withMaxBytes(256 * 1024)->withMaxDuration(20.0)->sendRequest($req);
        } catch (Throwable) {
            // Best-effort cleanup: never mask the actual result or failure.
        }
    }

    /**
     * Interprets a Responses API object: handles background states, client-side `video_read_call` loops,
     * and completed structured JSON / Markdown outputs.
     *
     * @param array<string,mixed> $data
     */
    private function interpretResponse(string $key, array $data, VideoVisionRequest $request, ?string $fileId): VideoVisionResult
    {
        $rounds = 0;
        $usage = self::extractUsage($data);

        while (true) {
            $responseId = is_string($data['id'] ?? null) ? $data['id'] : null;
            $status = (string) ($data['status'] ?? 'completed');

            // Service client-side `video_read` calls if execution === 'client' and the model asks for slices/frames.
            $clientCalls = $request->execution === 'client' ? self::extractClientVideoCalls($data) : [];
            if ($clientCalls !== [] && $responseId !== null && $rounds < self::MAX_CLIENT_TOOL_ROUNDS) {
                $rounds++;
                $outputs = [];
                foreach ($clientCalls as $call) {
                    $outputs[] = $this->executeClientVideoCall($call, $request);
                }
                $followUp = [
                    'model' => trim($request->model) ?: self::DEFAULT_MODEL,
                    'previous_response_id' => $responseId,
                    'tools' => $request->persistent
                        ? [['type' => 'video_read', 'execution' => 'client'], ['type' => 'clock']]
                        : [['type' => 'video_read', 'execution' => 'client']],
                    'input' => $outputs,
                ];
                if ($request->mode !== 'reference') {
                    $followUp['text'] = [
                        'format' => [
                            'type' => 'json_schema',
                            'name' => 'video_vision_dossier',
                            'strict' => true,
                            'schema' => VideoVisionPrompts::jsonSchema($request->mode),
                        ],
                    ];
                }
                if ($request->persistent) {
                    $followUp['background'] = true;
                }
                $data = $this->postJson($key, '/v1/responses', $followUp, $request->persistent ? 60 : self::SYNC_TIMEOUT);
                $usage = self::mergeUsage($usage, self::extractUsage($data));
                continue;
            }

            if (in_array($status, ['queued', 'in_progress'], true)) {
                $label = $status === 'queued'
                    ? 'Analyse approfondie en file d’attente…'
                    : ($request->persistent
                        ? 'Visionnage approfondi en cours (zoom temporel et écoute audio)…'
                        : 'Visionnage de la vidéo en cours…');

                return new VideoVisionResult(
                    status: VideoVisionResult::STATUS_IN_PROGRESS,
                    providerResponseId: $responseId,
                    providerFileId: $fileId,
                    usage: $usage,
                    progressLabel: $label,
                );
            }

            if (in_array($status, ['failed', 'cancelled', 'incomplete'], true)) {
                $err = (string) ($data['error']['message'] ?? $data['incomplete_details']['reason'] ?? "statut {$status}");
                $err = str_replace($key, '***', $err);
                throw new RuntimeException('Le moteur de visionnage a échoué : ' . mb_substr($err, 0, 260));
            }

            $text = self::extractOutputText($data);
            if ($text === '') {
                throw new RuntimeException('Le moteur de visionnage n’a renvoyé aucun contenu.');
            }

            if ($request->mode === 'reference') {
                return new VideoVisionResult(
                    status: VideoVisionResult::STATUS_COMPLETED,
                    providerResponseId: $responseId,
                    providerFileId: $fileId,
                    structured: null,
                    markdown: $text,
                    usage: $usage,
                    progressLabel: 'Fiche de référence terminée.',
                );
            }

            $structured = self::decodeJson($text);
            $markdown = $structured !== null
                ? VideoVisionPrompts::renderMarkdown($structured, $request->mode)
                : $text;

            return new VideoVisionResult(
                status: VideoVisionResult::STATUS_COMPLETED,
                providerResponseId: $responseId,
                providerFileId: $fileId,
                structured: $structured,
                markdown: $markdown,
                usage: $usage,
                progressLabel: 'Analyse vidéo terminée.',
            );
        }
    }

    /**
     * Streams a local video file directly to OpenAI Files API (`purpose=user_data`) via cURL `CURLFile`
     * so 500 MB–2 GB videos never exceed PHP memory_limit.
     */
    private function uploadFile(string $key, string $localPath, string $fileName, string $mimeType): string
    {
        if (!is_file($localPath) || !is_readable($localPath)) {
            throw new RuntimeException('Le fichier vidéo local est introuvable pour l’envoi.');
        }
        $url = rtrim($this->baseUrl, '/') . '/v1/files';
        if (!str_starts_with($url, 'https://')) {
            throw new RuntimeException('URL fournisseur invalide (HTTPS requis).');
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Impossible d’initialiser le transfert vidéo.');
        }
        try {
            $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($fileName)) ?: 'video.mp4';
            $postFields = [
                'purpose' => 'user_data',
                'file' => new \CURLFile($localPath, $mimeType ?: 'video/mp4', $safeName),
            ];
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $postFields,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key],
                CURLOPT_TIMEOUT => self::UPLOAD_TIMEOUT,
                CURLOPT_CONNECTTIMEOUT => 20,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            ]);
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $curlErr = curl_error($ch);
        } finally {
            curl_close($ch);
        }

        if (!is_string($raw) || $curlErr !== '') {
            throw new RuntimeException('Transfert vidéo impossible : ' . mb_substr(str_replace($key, '***', $curlErr), 0, 200));
        }
        $decoded = json_decode($raw, true);
        if ($status < 200 || $status >= 300 || !is_array($decoded) || !is_string($decoded['id'] ?? null)) {
            $err = is_array($decoded) ? (string) ($decoded['error']['message'] ?? '') : '';
            $err = str_replace($key, '***', $err);
            throw new RuntimeException("Le transfert vidéo a répondu {$status}" . ($err !== '' ? ' : ' . mb_substr($err, 0, 220) : '.'));
        }

        return $decoded['id'];
    }

    /**
     * Executes a client-side `video_read_call` locally via ffmpeg/ffprobe without ever uploading the raw video.
     * Matches OpenAI Responses API `video_read_call_output` contract (`execution: "client"`, `status: "completed"`,
     * `output: { frames?: [{ timestamp_seconds, image_url }], audio?: { start_seconds, audio_url } }`).
     *
     * @param array<string,mixed> $call
     * @return array<string,mixed>
     */
    private function executeClientVideoCall(array $call, VideoVisionRequest $request): array
    {
        $callId = (string) ($call['call_id'] ?? $call['id'] ?? '');
        $startSec = max(0.0, (float) ($call['start_seconds'] ?? 0.0));
        $videoDur = (float) ($request->facts['duration'] ?? ($startSec + 10.0));
        $endSec = (float) ($call['end_seconds'] ?? $videoDur);
        if ($endSec <= $startSec) {
            $endSec = min($videoDur > $startSec ? $videoDur : $startSec + 2.0, $startSec + 10.0);
        }

        $modalities = is_array($call['modalities'] ?? null)
            ? array_values(array_filter(array_map('strval', $call['modalities'])))
            : ['frames'];

        $framesSpec = is_array($call['frames'] ?? null) ? $call['frames'] : [];
        $fps = (float) ($framesSpec['fps'] ?? 2.0);
        $width = (int) ($framesSpec['size']['width'] ?? 640);
        $dur = max(0.05, $endSec - $startSec);
        $maxFrames = max(1, min(24, (int) ceil($dur * max(0.5, min(10.0, $fps)))));

        $output = [];

        if (in_array('frames', $modalities, true)) {
            $frames = $this->inspector->extractFrames($request->localPath, $startSec, $endSec, $fps, $maxFrames, max(320, min(1280, $width)));
            $count = count($frames);
            $frameItems = [];
            $prevTs = -1.0;
            foreach ($frames as $idx => $frame) {
                // Strictly increasing timestamps strictly inside [startSec, endSec) as required by OpenAI Responses API.
                $ts = round($startSec + (($idx + 0.5) * $dur / max(1, $count)), 3);
                if ($ts <= $prevTs) {
                    $ts = round($prevTs + 0.001, 3);
                }
                if ($ts >= $endSec) {
                    break;
                }
                $prevTs = $ts;
                $frameItems[] = [
                    'timestamp_seconds' => $ts,
                    'image_url' => 'data:' . $frame['mime'] . ';base64,' . $frame['base64'],
                ];
            }
            if ($frameItems === [] && $frames !== []) {
                $frameItems[] = [
                    'timestamp_seconds' => $startSec,
                    'image_url' => 'data:' . $frames[0]['mime'] . ';base64,' . $frames[0]['base64'],
                ];
            }
            if ($frameItems !== []) {
                $output['frames'] = $frameItems;
            }
        }

        if (in_array('audio', $modalities, true) && ($request->facts['has_audio'] ?? false)) {
            $seg = $this->inspector->extractAudioSegment($request->localPath, $startSec, $endSec);
            if ($seg !== null) {
                $output['audio'] = [
                    'start_seconds' => $startSec,
                    'audio_url' => 'data:' . $seg['mime'] . ';base64,' . $seg['base64'],
                ];
            }
        }

        return [
            'type' => 'video_read_call_output',
            'execution' => 'client',
            'status' => 'completed',
            'call_id' => $callId,
            'output' => $output !== [] ? $output : (object) [],
        ];
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function postJson(string $key, string $path, array $payload, int $timeout): array
    {
        $req = $this->requests->createRequest('POST', rtrim($this->baseUrl, '/') . $path)
            ->withHeader('Authorization', 'Bearer ' . $key)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streams->createStream(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));

        try {
            $response = $this->http->withHttpsOnly()
                ->withMaxBytes(128 * 1024 * 1024)
                ->withMaxDuration((float) $timeout)
                ->withIdleTimeout((float) $timeout)
                ->sendRequest($req);
        } catch (Throwable $e) {
            throw new RuntimeException('Service de visionnage injoignable : ' . mb_substr(str_replace($key, '***', $e->getMessage()), 0, 200), previous: $e);
        }

        $decoded = json_decode((string) $response->getBody(), true);
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300 || !is_array($decoded)) {
            $err = is_array($decoded) ? (string) ($decoded['error']['message'] ?? '') : '';
            $err = str_replace($key, '***', $err);
            throw new RuntimeException("Le moteur de visionnage a répondu {$status}" . ($err !== '' ? ' : ' . mb_substr($err, 0, 240) : '.'));
        }

        return $decoded;
    }

    /** @return array<string,mixed> */
    private function getJson(string $key, string $path, int $timeout): array
    {
        $req = $this->requests->createRequest('GET', rtrim($this->baseUrl, '/') . $path)
            ->withHeader('Authorization', 'Bearer ' . $key);
        $response = $this->http->withHttpsOnly()
            ->withMaxBytes(128 * 1024 * 1024)
            ->withMaxDuration((float) $timeout)
            ->sendRequest($req);
        $decoded = json_decode((string) $response->getBody(), true);
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300 || !is_array($decoded)) {
            $err = is_array($decoded) ? (string) ($decoded['error']['message'] ?? '') : '';
            $err = str_replace($key, '***', $err);
            throw new RuntimeException("Suivi du visionnage impossible ({$status})" . ($err !== '' ? ' : ' . mb_substr($err, 0, 200) : '.'));
        }

        return $decoded;
    }

    private function requireKey(): string
    {
        $key = trim((string) $this->apiKey);
        if ($key === '') {
            throw new RuntimeException('La clé API OpenAI n’est pas configurée dans l’administration.');
        }

        return $key;
    }

    /**
     * @param array<string,mixed> $data
     * @return list<array<string,mixed>>
     */
    public static function extractClientVideoCalls(array $data): array
    {
        $calls = [];
        foreach ((array) ($data['output'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (($item['type'] ?? '') === 'video_read_call' && (($item['execution'] ?? 'client') === 'client')) {
                $calls[] = $item;
            }
        }

        return $calls;
    }

    /** @param array<string,mixed> $data */
    public static function extractOutputText(array $data): string
    {
        if (is_string($data['output_text'] ?? null) && trim($data['output_text']) !== '') {
            return trim($data['output_text']);
        }
        $parts = [];
        foreach ((array) ($data['output'] ?? []) as $item) {
            if (!is_array($item) || ($item['type'] ?? '') !== 'message') {
                continue;
            }
            foreach ((array) ($item['content'] ?? []) as $block) {
                if (is_array($block) && in_array($block['type'] ?? '', ['output_text', 'text'], true) && is_string($block['text'] ?? null)) {
                    $parts[] = $block['text'];
                }
            }
        }

        return trim(implode("\n", $parts));
    }

    /**
     * @param array<string,mixed> $data
     * @return array{input_tokens:int,cached_tokens:int,output_tokens:int,cost_usd:?float}
     */
    public static function extractUsage(array $data): array
    {
        $u = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        $cached = (int) ($u['input_tokens_details']['cached_tokens'] ?? 0);
        $totalInput = (int) ($u['input_tokens'] ?? 0);

        return [
            'input_tokens' => max(0, $totalInput - $cached),
            'cached_tokens' => max(0, $cached),
            'output_tokens' => max(0, (int) ($u['output_tokens'] ?? 0)),
            'cost_usd' => null,
        ];
    }

    /**
     * @param array{input_tokens:int,cached_tokens:int,output_tokens:int,cost_usd:?float} $a
     * @param array{input_tokens:int,cached_tokens:int,output_tokens:int,cost_usd:?float} $b
     * @return array{input_tokens:int,cached_tokens:int,output_tokens:int,cost_usd:?float}
     */
    private static function mergeUsage(array $a, array $b): array
    {
        return [
            'input_tokens' => $a['input_tokens'] + $b['input_tokens'],
            'cached_tokens' => $a['cached_tokens'] + $b['cached_tokens'],
            'output_tokens' => $a['output_tokens'] + $b['output_tokens'],
            'cost_usd' => ($a['cost_usd'] === null && $b['cost_usd'] === null) ? null : (float) ($a['cost_usd'] ?? 0.0) + (float) ($b['cost_usd'] ?? 0.0),
        ];
    }

    /** @return array<string,mixed>|null */
    public static function decodeJson(string $text): ?array
    {
        $raw = trim($text);
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $raw, $m) === 1) {
            $raw = $m[1];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }
}
