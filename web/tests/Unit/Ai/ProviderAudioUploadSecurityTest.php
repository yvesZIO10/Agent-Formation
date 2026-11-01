<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Exceptions\ApiException;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderAudioUpload;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderUploadReader;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;

final class ProviderAudioUploadSecurityTest extends TestCase
{
    public function testValidAudioUsesServerDerivedIdentity(): void
    {
        $wav = self::wavFixture();
        $upload = ProviderAudioUpload::fromUploadedFile(
            $this->upload($wav, 'voice.wav', 'audio/wav'),
        );

        self::assertSame($wav, $upload->contents);
        self::assertSame('audio/wav', $upload->contentType);
        self::assertSame('wav', $upload->extension);
        self::assertSame('provider-audio.wav', $upload->filename);
    }

    /** @dataProvider rejectedUploads */
    public function testRejectsDangerousOrMismatchedAudioUploads(
        string $contents,
        string $filename,
        string $contentType,
    ): void {
        $this->expectException(ApiException::class);
        ProviderAudioUpload::fromUploadedFile(
            $this->upload($contents, $filename, $contentType),
        );
    }

    /** @return iterable<string,array{string,string,string}> */
    public static function rejectedUploads(): iterable
    {
        $wav = self::wavFixture();

        yield 'dangerous PHP extension' => [$wav, 'voice.php', 'audio/wav'];
        yield 'double extension' => [$wav, 'voice.wav.php', 'audio/wav'];
        yield 'MIME mismatch' => [$wav, 'voice.mp3', 'audio/mpeg'];
        yield 'active polyglot trailer' => [
            $wav . '<?php echo "owned"; ?>',
            'voice.wav',
            'audio/wav',
        ];
        yield 'fake WAV' => ['RIFFfakeWAVE', 'voice.wav', 'audio/wav'];
    }

    public function testRejectsOversizedDeclaredAudioBeforeReading(): void
    {
        $upload = new UploadedFile(
            (new StreamFactory())->createStream(self::wavFixture()),
            25 * 1024 * 1024 + 1,
            UPLOAD_ERR_OK,
            'voice.wav',
            'audio/wav',
        );

        $this->expectException(ApiException::class);
        ProviderAudioUpload::fromUploadedFile($upload);
    }

    public function testProviderUploadReaderAcceptsTerminalEofRead(): void
    {
        $contents = self::wavFixture();
        $reads = 0;
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('eof')->willReturnCallback(
            static function () use (&$reads): bool {
                return $reads >= 2;
            }
        );
        $stream->method('read')->willReturnCallback(
            static function () use (&$reads, $contents): string {
                $reads++;

                return $reads === 1 ? $contents : '';
            }
        );

        $upload = $this->createMock(UploadedFileInterface::class);
        $upload->method('getError')->willReturn(UPLOAD_ERR_OK);
        $upload->method('getSize')->willReturn(strlen($contents));
        $upload->method('getStream')->willReturn($stream);

        self::assertSame(
            $contents,
            ProviderUploadReader::read($upload, strlen($contents) + 1)
        );
    }

    public function testKlingDoesNotPublishRawVoiceSampleOnAvataworkCdn(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3)
            . '/src/Ai/Infrastructure/Services/FalAi/KlingVoiceService.php');

        self::assertIsString($source);
        self::assertStringContainsString(
            'ProviderAudioUpload::fromUploadedFile($file)',
            $source,
        );
        self::assertStringContainsString('sendSynchronousRequest(', $source);
        self::assertStringNotContainsString('Visibility::PUBLIC', $source);
        self::assertStringNotContainsString('https://fal.run/', $source);
    }

    private function upload(
        string $contents,
        string $filename,
        string $contentType,
    ): UploadedFile {
        return new UploadedFile(
            (new StreamFactory())->createStream($contents),
            strlen($contents),
            UPLOAD_ERR_OK,
            $filename,
            $contentType,
        );
    }

    private static function wavFixture(): string
    {
        $format = pack('vvVVvv', 1, 1, 8000, 16000, 2, 16);
        $payload = 'WAVE'
            . 'fmt '
            . pack('V', strlen($format))
            . $format
            . 'data'
            . pack('V', 2)
            . "\x00\x00";

        return 'RIFF' . pack('V', strlen($payload)) . $payload;
    }
}
