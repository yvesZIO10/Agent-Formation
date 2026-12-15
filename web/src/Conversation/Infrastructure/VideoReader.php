<?php

declare(strict_types=1);

namespace Conversation\Infrastructure;

use Ai\Application\VideoVision\VideoVisionEngine;
use Ai\Application\VideoVision\VideoVisionPrompts;
use Ai\Application\VideoVision\VideoVisionRequest;
use Ai\Infrastructure\VideoVision\FfmpegVideoInspector;
use Conversation\Domain\Entities\VideoVisionJobEntity;
use RuntimeException;

/**
 * Backward-compatible synchronous facade over `VideoVisionEngine` (used by `ImportMediaToProjectTool`
 * for `as_reference: true` cinema reference sheets). Delegates to whichever provider/model is active
 * in `option.video_vision` (default: OpenAI `gpt-6.3-astra`).
 */
class VideoReader
{
    public function __construct(
        private VideoVisionEngine $engine,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->engine->isConfigured();
    }

    /** The reference sheet of a video, in Markdown. $transcript: what Whisper heard, may be empty. */
    public function read(string $path, string $transcript = ''): string
    {
        $cfg = $this->engine->config();
        if (!$cfg['configured']) {
            throw new RuntimeException('Aucun moteur de visionnage vidéo n’est réglé.');
        }

        $facts = $this->engine->inspector()->measure($path);
        $driver = $this->engine->driver($cfg['provider']);
        $mime = (string) ((new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'video/mp4');

        $req = new VideoVisionRequest(
            localPath: $path,
            mimeType: $mime,
            fileName: basename($path) ?: 'video.mp4',
            mode: VideoVisionJobEntity::MODE_REFERENCE,
            model: $cfg['model'],
            execution: $cfg['execution'],
            persistent: false,
            persistentDeadline: null,
            instructions: null,
            facts: $facts,
            transcript: $driver->supportsNativeAudio() ? '' : $transcript,
        );

        $result = $driver->start($req);

        return $result->markdown;
    }

    /** @param array{duration:?float,size:?string,cuts:list<float>} $facts */
    public static function prompt(array $facts, string $transcript): string
    {
        return VideoVisionPrompts::buildPrompt(
            new VideoVisionRequest(
                localPath: '',
                mimeType: 'video/mp4',
                fileName: 'video.mp4',
                mode: VideoVisionJobEntity::MODE_REFERENCE,
                model: VideoVisionEngine::DEFAULT_OPENAI_MODEL,
                facts: [
                    'duration' => $facts['duration'] ?? null,
                    'size' => $facts['size'] ?? null,
                    'fps' => null,
                    'has_audio' => true,
                    'cuts' => $facts['cuts'] ?? [],
                ],
                transcript: $transcript,
            ),
            nativeAudio: false,
        );
    }

    public static function time(float $seconds): string
    {
        return VideoVisionPrompts::time($seconds);
    }

    /** @return array{duration:?float,size:?string,cuts:list<float>} */
    public static function facts(string $log): array
    {
        $parsed = FfmpegVideoInspector::parseFfmpegLog($log);

        return [
            'duration' => $parsed['duration'],
            'size' => $parsed['size'],
            'cuts' => $parsed['cuts'],
        ];
    }
}
