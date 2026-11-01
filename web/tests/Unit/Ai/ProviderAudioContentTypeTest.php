<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Exceptions\ApiException;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaInspector;
use PHPUnit\Framework\TestCase;

/**
 * Fal serves the music it generates with "Content-Type:
 * application/octet-stream". The download was refused because that header is
 * not an audio type, so a track fal had finished never reached the
 * composition and the request answered "the AI provider could not complete
 * this request".
 */
class ProviderAudioContentTypeTest extends TestCase
{
    /** Smallest RIFF/WAVE envelope the inspector accepts. */
    private function wave(): string
    {
        $fmt = pack('vvVVvv', 1, 1, 44100, 88200, 2, 16);

        return 'RIFF'
            . pack('V', 4 + 8 + strlen($fmt) + 8 + 4)
            . 'WAVE'
            . 'fmt ' . pack('V', strlen($fmt)) . $fmt
            . 'data' . pack('V', 4) . "\x00\x00\x00\x00";
    }

    public function testAudioAnnouncedAsABinaryStreamIsIdentifiedFromItsBytes(): void
    {
        $media = ProviderMediaInspector::inspectAudio(
            $this->wave(),
            'application/octet-stream'
        );

        $this->assertSame('audio/wav', $media->contentType);
        $this->assertSame('wav', $media->extension);
    }

    public function testABinaryStreamThatIsNotAudioIsStillRefused(): void
    {
        $this->expectException(ApiException::class);

        ProviderMediaInspector::inspectAudio(
            "%PDF-1.7\n" . str_repeat('x', 64),
            'application/octet-stream'
        );
    }

    public function testADeclaredTypeThatContradictsTheBytesIsStillRefused(): void
    {
        $this->expectException(ApiException::class);

        ProviderMediaInspector::inspectAudio($this->wave(), 'audio/mpeg');
    }
}
