<?php

declare(strict_types=1);

namespace Ai\Application\VideoVision;

/**
 * Immutable input contract passed to any VideoVisionDriverInterface implementation.
 */
final readonly class VideoVisionRequest
{
    /**
     * @param array{duration:?float,size:?string,fps:?float,has_audio:bool,cuts:list<float>} $facts
     */
    public function __construct(
        public string $localPath,
        public string $mimeType,
        public string $fileName,
        public string $mode,
        public string $model,
        public string $execution = 'server',
        public bool $persistent = false,
        public ?string $persistentDeadline = '24h',
        public ?string $instructions = null,
        public array $facts = ['duration' => null, 'size' => null, 'fps' => null, 'has_audio' => false, 'cuts' => []],
        public string $transcript = '',
        public ?string $videoId = null,
    ) {
    }
}
