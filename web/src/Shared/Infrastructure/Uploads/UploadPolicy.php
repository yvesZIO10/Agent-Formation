<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Uploads;

use Ai\Infrastructure\Services\Tools\Media\ConversationMediaCatalogue;
use Psr\Http\Message\UploadedFileInterface;
use ZipArchive;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;

final class UploadPolicy
{
    public function __construct(
        private ?SafeFileRemover $files = null,
    ) {
    }

    private function files(): SafeFileRemover
    {
        return $this->files ??= new SafeFileRemover();
    }

    public const CHAT_MAX_BYTES = 25 * 1024 * 1024;
    public const CHAT_MAX_FILES = 10;
    public const CHAT_MAX_TOTAL_BYTES = 50 * 1024 * 1024;
    public const SOURCE_MAX_BYTES = 25 * 1024 * 1024;
    public const AUDIO_MAX_BYTES = 25 * 1024 * 1024;
    /** About 1 h 30 of MP3 at 128 kb/s with room to spare; the server's upload limit is 200 MB. */
    public const MEETING_MAX_BYTES = 190 * 1024 * 1024;
    public const AVATAR_MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_IMAGE_PIXELS = 25_000_000;
    public const MAX_AVATAR_DIMENSION = 1024;

    /** @param list<ValidatedUpload> $uploads */
    public function assertChatCollection(array $uploads): void
    {
        if (count($uploads) > self::CHAT_MAX_FILES) {
            throw new UploadValidationException('A maximum of 10 files is allowed.');
        }

        $total = array_sum(array_map(
            static fn(ValidatedUpload $upload): int => $upload->size,
            $uploads
        ));
        if ($total > self::CHAT_MAX_TOTAL_BYTES) {
            throw new UploadValidationException('The combined file size cannot exceed 50 MB.');
        }
    }

    public function validate(
        UploadedFileInterface $file,
        UploadKind $kind,
    ): ValidatedUpload {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new UploadValidationException('The uploaded file is invalid.');
        }

        $filename = trim((string) $file->getClientFilename());
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($extension === '') {
            throw new UploadValidationException('A file extension is required.');
        }

        $maxBytes = match ($kind) {
            UploadKind::CHAT => self::CHAT_MAX_BYTES,
            UploadKind::SOURCE => self::SOURCE_MAX_BYTES,
            UploadKind::AUDIO => self::AUDIO_MAX_BYTES,
            UploadKind::MEETING => self::MEETING_MAX_BYTES,
            UploadKind::AVATAR => self::AVATAR_MAX_BYTES,
        };

        $declaredSize = $file->getSize();
        if ($declaredSize !== null && $declaredSize > $maxBytes) {
            throw new UploadValidationException('The uploaded file is too large.');
        }

        $contents = $this->readBounded($file, $maxBytes);
        $size = strlen($contents);
        if ($size === 0) {
            throw new UploadValidationException('The uploaded file is empty.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = strtolower((string) $finfo->buffer($contents));
        if (!$this->isAllowed($extension, $mimeType, $kind, $contents)) {
            throw new UploadValidationException('This file type is not allowed.');
        }

        $width = null;
        $height = null;
        if (str_starts_with($mimeType, 'image/')) {
            $dimensions = @getimagesizefromstring($contents);
            if (!is_array($dimensions)) {
                throw new UploadValidationException('The uploaded image is invalid.');
            }

            $width = (int) $dimensions[0];
            $height = (int) $dimensions[1];
            if ($width < 1 || $height < 1 || $width * $height > self::MAX_IMAGE_PIXELS) {
                throw new UploadValidationException('The uploaded image dimensions are not allowed.');
            }

            if (
                $kind === UploadKind::AVATAR
                && ($width > self::MAX_AVATAR_DIMENSION || $height > self::MAX_AVATAR_DIMENSION)
            ) {
                throw new UploadValidationException('Avatar dimensions cannot exceed 1024 x 1024 pixels.');
            }
        }

        return new ValidatedUpload(
            $contents,
            $filename,
            $extension,
            $mimeType,
            $size,
            $width,
            $height,
        );
    }

    private function readBounded(UploadedFileInterface $file, int $maxBytes): string
    {
        $stream = $file->getStream();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $contents = '';
        while (!$stream->eof()) {
            $remaining = $maxBytes + 1 - strlen($contents);
            if ($remaining <= 0) {
                throw new UploadValidationException('The uploaded file is too large.');
            }

            $chunk = $stream->read(min(8192, $remaining));
            if ($chunk === '') {
                break;
            }
            $contents .= $chunk;
        }

        if (strlen($contents) > $maxBytes) {
            throw new UploadValidationException('The uploaded file is too large.');
        }

        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        return $contents;
    }

    private function isAllowed(
        string $extension,
        string $mimeType,
        UploadKind $kind,
        string $contents,
    ): bool {
        $image = [
            'jpg' => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png' => ['image/png'],
            'webp' => ['image/webp'],
        ];
        $documents = [
            'pdf' => ['application/pdf'],
            'doc' => ['application/msword', 'application/octet-stream'],
            'docx' => [
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/zip',
                'application/octet-stream',
            ],
            'odt' => ['application/vnd.oasis.opendocument.text', 'application/zip'],
            'txt' => ['text/plain'],
            'md' => ['text/plain', 'text/markdown'],
            'csv' => ['text/plain', 'text/csv', 'application/csv'],
            'json' => ['application/json', 'text/plain'],
            'yaml' => ['application/yaml', 'text/yaml', 'text/plain'],
            'yml' => ['application/yaml', 'text/yaml', 'text/plain'],
            'xml' => ['application/xml', 'text/xml', 'text/plain'],
        ];
        $audio = [
            'webm' => ['audio/webm', 'video/webm', 'application/octet-stream'],
            'ogg' => ['audio/ogg', 'application/ogg'],
            'mp3' => ['audio/mpeg'],
            'mpeg' => ['audio/mpeg'],
            'mpga' => ['audio/mpeg'],
            'flac' => ['audio/flac', 'audio/x-flac', 'application/octet-stream'],
            'wav' => ['audio/wav', 'audio/x-wav', 'audio/vnd.wave'],
            'm4a' => ['audio/mp4', 'video/mp4', 'application/octet-stream'],
            'mp4' => ['audio/mp4', 'video/mp4'],
        ];

        $allowed = match ($kind) {
            // A recording too, as far as the chat's transcription tool reads it:
            // the composer offers them since V5.1 and a refusal here broke it.
            UploadKind::CHAT => $documents + $image
                + array_intersect_key($audio, array_flip(ConversationMediaCatalogue::AUDIBLE)),
            UploadKind::SOURCE => $documents,
            UploadKind::AUDIO, UploadKind::MEETING => $audio,
            UploadKind::AVATAR => $image,
        };

        if (!isset($allowed[$extension]) || !in_array($mimeType, $allowed[$extension], true)) {
            return false;
        }

        if (!$this->hasExpectedSignature($contents, $extension)) {
            return false;
        }

        if (in_array($extension, ['docx', 'odt'], true)) {
            return $this->isExpectedOfficeArchive($contents, $extension);
        }

        return true;
    }

    private function hasExpectedSignature(
        string $contents,
        string $extension,
    ): bool {
        return match ($extension) {
            'pdf' => str_starts_with($contents, '%PDF-'),
            'doc' => str_starts_with(
                $contents,
                "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"
            ),
            'docx', 'odt' => str_starts_with($contents, "PK\x03\x04"),
            'webm' => str_starts_with($contents, "\x1A\x45\xDF\xA3"),
            'ogg' => str_starts_with($contents, 'OggS'),
            'mp3', 'mpeg', 'mpga' => str_starts_with($contents, 'ID3')
                || (
                    strlen($contents) > 1
                    && ord($contents[0]) === 0xFF
                    && (ord($contents[1]) & 0xE0) === 0xE0
                ),
            'flac' => str_starts_with($contents, 'fLaC'),
            'wav' => str_starts_with($contents, 'RIFF')
                && substr($contents, 8, 4) === 'WAVE',
            'm4a', 'mp4' => strlen($contents) >= 12
                && substr($contents, 4, 4) === 'ftyp',
            default => true,
        };
    }

    private function isExpectedOfficeArchive(string $contents, string $extension): bool
    {
        if (!class_exists(ZipArchive::class)) {
            return false;
        }

        $tmp = $this->files()->temporaryFile('avata-upload-');
        if ($tmp === false) {
            return false;
        }

        try {
            file_put_contents($tmp, $contents);
            $zip = new ZipArchive();
            if ($zip->open($tmp) !== true) {
                return false;
            }

            try {
                if ($zip->numFiles > 10_000) {
                    return false;
                }

                $uncompressedBytes = 0;
                for ($index = 0; $index < $zip->numFiles; $index++) {
                    $entry = $zip->statIndex($index);
                    if (!is_array($entry)) {
                        return false;
                    }
                    $uncompressedBytes += (int) $entry['size'];
                    if ($uncompressedBytes > 100 * 1024 * 1024) {
                        return false;
                    }
                }

                return $extension === 'docx'
                    ? $zip->locateName('[Content_Types].xml') !== false
                        && $zip->locateName('word/document.xml') !== false
                    : $zip->locateName('mimetype') !== false
                        && trim((string) $zip->getFromName('mimetype'))
                            === 'application/vnd.oasis.opendocument.text';
            } finally {
                $zip->close();
            }
        } finally {
            $this->files()->removeFile($tmp, FileRemovalPurpose::TEMPORARY);
        }
    }
}
