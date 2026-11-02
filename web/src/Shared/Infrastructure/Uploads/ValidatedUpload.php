<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Uploads;

final readonly class ValidatedUpload
{
    public function __construct(
        public string $contents,
        public string $filename,
        public string $extension,
        public string $mimeType,
        public int $size,
        public ?int $width = null,
        public ?int $height = null,
    ) {
    }

    /**
     * The MIME type to hand a speech-to-text provider.
     *
     * `mimeType` is what finfo read out of the bytes, and finfo labels an
     * audio-only WebM container `video/webm` — which transcription endpoints
     * reject. The extension is the only signal that distinguishes the two, so
     * it decides; anything unrecognised keeps the detected value.
     */
    public function providerAudioMimeType(): string
    {
        return match ($this->extension) {
            'webm' => 'audio/webm',
            'm4a' => 'audio/mp4',
            'mp3', 'mpeg', 'mpga' => 'audio/mpeg',
            'flac' => 'audio/flac',
            default => $this->mimeType,
        };
    }
}
