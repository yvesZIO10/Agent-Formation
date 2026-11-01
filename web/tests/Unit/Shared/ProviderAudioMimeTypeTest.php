<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Uploads\ValidatedUpload;

final class ProviderAudioMimeTypeTest extends TestCase
{
    /**
     * finfo reads the container, not the track list, so a browser dictation
     * recorded as audio-only WebM comes back as video/webm — which speech-to-
     * text endpoints reject. The chat dictation path forwarded that value raw.
     */
    public function testAnAudioOnlyWebmIsNotAnnouncedAsVideo(): void
    {
        self::assertSame(
            'audio/webm',
            $this->upload('webm', 'video/webm')->providerAudioMimeType(),
        );
    }

    /** @dataProvider containerProvider */
    public function testKnownContainersAreNamedByTheirExtension(
        string $extension,
        string $detected,
        string $expected,
    ): void {
        self::assertSame(
            $expected,
            $this->upload($extension, $detected)->providerAudioMimeType(),
        );
    }

    /** @return array<string,array{string,string,string}> */
    public static function containerProvider(): array
    {
        return [
            'webm' => ['webm', 'video/webm', 'audio/webm'],
            'm4a' => ['m4a', 'video/mp4', 'audio/mp4'],
            'mp3' => ['mp3', 'audio/mpeg', 'audio/mpeg'],
            'mpga' => ['mpga', 'application/octet-stream', 'audio/mpeg'],
            'flac' => ['flac', 'audio/x-flac', 'audio/flac'],
        ];
    }

    public function testAnUnrecognisedExtensionKeepsTheDetectedType(): void
    {
        // Guessing beyond the known containers would be worse than passing
        // through what the bytes actually said.
        self::assertSame(
            'audio/wav',
            $this->upload('wav', 'audio/wav')->providerAudioMimeType(),
        );
    }

    private function upload(string $extension, string $mimeType): ValidatedUpload
    {
        return new ValidatedUpload(
            contents: 'bytes',
            filename: 'dictation.' . $extension,
            extension: $extension,
            mimeType: $mimeType,
            size: 5,
        );
    }
}
