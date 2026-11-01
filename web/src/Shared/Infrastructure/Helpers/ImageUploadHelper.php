<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Helpers;

use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;

final class ImageUploadHelper
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    public const MAX_PIXELS = 25_000_000;

    /** @var array<string, string> */
    private const MIME_TO_EXTENSION = [
        'image/jpeg' => 'jpg',
        'image/jpg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'image/x-icon' => 'ico',
        'image/vnd.microsoft.icon' => 'ico',
    ];

    /**
     * @throws InvalidArgumentException
     */
    public function assertAllowedImage(UploadedFileInterface $file): void
    {
        $this->assertDeclaredSize($file);
        $stream = $file->getStream();
        $data = $this->readBounded($file, $stream);

        if ($data === '') {
            throw new InvalidArgumentException('Unsupported image type');
        }

        $sniffed = $this->sniff($data);
        $this->assertValidImageContent($data, $sniffed['ext']);

        $this->rewindStream($stream);
    }

    /**
     * Resolve MIME type and safe file extension from upload content.
     * Rewinds the file stream when seekable.
     *
     * @return array{mime: string, ext: string}
     * @throws InvalidArgumentException
     */
    public function resolveType(UploadedFileInterface $file): array
    {
        $this->assertDeclaredSize($file);
        $stream = $file->getStream();
        $data = $this->readBounded($file, $stream);

        if ($data === '') {
            throw new InvalidArgumentException('Unsupported image type');
        }

        $type = $this->sniff($data);
        $this->assertValidImageContent($data, $type['ext']);
        $this->rewindStream($stream);

        return $type;
    }

    /**
     * @return array{mime: string, ext: string}
     * @throws InvalidArgumentException
     */
    private function sniff(string $fileData): array
    {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);

        if ($finfo === false) {
            throw new InvalidArgumentException('Unsupported image type');
        }

        $mimeType = finfo_buffer($finfo, $fileData);
        finfo_close($finfo);

        if (!is_string($mimeType) || !array_key_exists($mimeType, self::MIME_TO_EXTENSION)) {
            throw new InvalidArgumentException('Unsupported image type');
        }

        return [
            'mime' => $mimeType,
            'ext' => self::MIME_TO_EXTENSION[$mimeType],
        ];
    }

    /**
     * @throws InvalidArgumentException
     */
    private function assertValidImageContent(string $fileData, string $ext): void
    {
        // PHP hidden in a picture opens with « <?php ». The bare « <? » turns up
        // by chance in most real pictures of a few megabytes, and refused them
        // all, silently where nothing reports it (references, 27/10).
        if (stripos($fileData, '<?php') !== false) {
            throw new InvalidArgumentException('Unsafe image content');
        }

        $dimensions = getimagesizefromstring($fileData);
        if (!is_array($dimensions)) {
            throw new InvalidArgumentException('Unsupported image type');
        }

        $width = (int) ($dimensions[0] ?? 0);
        $height = (int) ($dimensions[1] ?? 0);
        if (
            $width < 1
            || $height < 1
            || $width > self::MAX_PIXELS
            || $height > self::MAX_PIXELS
            || $width * $height > self::MAX_PIXELS
        ) {
            throw new InvalidArgumentException(
                'Image dimensions exceed the allowed limit'
            );
        }

        if (
            $ext !== 'ico'
            && function_exists('imagecreatefromstring')
        ) {
            $image = @imagecreatefromstring($fileData);
            if ($image === false) {
                throw new InvalidArgumentException('Unsupported image type');
            }
            imagedestroy($image);
        }
    }

    private function readBounded(
        UploadedFileInterface $file,
        StreamInterface $stream,
    ): string {
        $this->assertDeclaredSize($file);

        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $data = '';
        while (!$stream->eof()) {
            $remaining = self::MAX_BYTES + 1 - strlen($data);
            if ($remaining <= 0) {
                throw new InvalidArgumentException(
                    'Image exceeds the allowed size'
                );
            }

            $chunk = $stream->read(min(8192, $remaining));
            if ($chunk === '') {
                break;
            }
            $data .= $chunk;
        }

        if (strlen($data) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Image exceeds the allowed size');
        }

        return $data;
    }

    private function assertDeclaredSize(UploadedFileInterface $file): void
    {
        $declaredSize = $file->getSize();
        if ($declaredSize !== null && $declaredSize > self::MAX_BYTES) {
            throw new InvalidArgumentException('Image exceeds the allowed size');
        }
    }

    private function rewindStream(StreamInterface $stream): void
    {
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
    }
}
