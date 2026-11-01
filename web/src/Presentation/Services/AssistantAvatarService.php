<?php

declare(strict_types=1);

namespace Presentation\Services;

use Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher;
use League\Flysystem\Visibility;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use RuntimeException;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Uploads\UploadKind;
use Shared\Infrastructure\Uploads\UploadPolicy;
use Shared\Infrastructure\Uploads\UploadValidationException;
use Throwable;

final class AssistantAvatarService
{
    public function __construct(
        private CdnInterface $cdn,
        private PublicHttpFetcher $fetcher,
        private UploadPolicy $uploads,
        private StreamFactoryInterface $streams,
        private UploadedFileFactoryInterface $uploadedFiles,
    ) {
    }

    public function store(?string $input): ?string
    {
        if ($input === null || trim($input) === '') {
            return null;
        }

        if (filter_var($input, FILTER_VALIDATE_URL)) {
            $ownedPath = $this->ownedPath($input);
            $contents = $ownedPath !== null
                ? $this->cdn->read('/' . ltrim($ownedPath, '/'))
                : $this->fetcher->fetch(
                    $input,
                    UploadPolicy::AVATAR_MAX_BYTES
                )->body;
        } else {
            $contents = base64_decode($input, true);
        }

        if (!is_string($contents) || $contents === '') {
            throw new UploadValidationException('The avatar is invalid.');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new UploadValidationException(
                'Only JPEG, PNG and WebP avatars are allowed.'
            ),
        };

        $stream = $this->streams->createStream($contents);
        $upload = $this->uploadedFiles->createUploadedFile(
            $stream,
            strlen($contents),
            UPLOAD_ERR_OK,
            'avatar.' . $extension,
            $mime
        );
        $validated = $this->uploads->validate($upload, UploadKind::AVATAR);
        $encoded = $this->encodeWebp($validated->contents);
        $path = ltrim($this->cdn->generatePath('webp'), '/');

        $this->cdn->write('/' . $path, $encoded, [
            'visibility' => Visibility::PUBLIC,
        ]);

        $url = $this->cdn->getUrl($path);
        if (!$url) {
            $this->deletePath($path);
            throw new RuntimeException('Unable to resolve the avatar URL.');
        }

        return strstr($url, '?', true) ?: $url;
    }

    public function deleteOwnedUrl(?string $url): void
    {
        if (!$url) {
            return;
        }

        $path = $this->ownedPath($url);
        if ($path === null) {
            return;
        }

        $this->deletePath($path);
    }

    private function ownedPath(string $url): ?string
    {
        $urlPath = (string) parse_url($url, PHP_URL_PATH);
        $marker = '/uploads/';
        $path = str_contains($urlPath, $marker)
            ? substr($urlPath, strpos($urlPath, $marker) + strlen($marker))
            : basename($urlPath);
        $path = ltrim($path, '/');
        if ($path === '') {
            return null;
        }

        $expected = $this->cdn->getUrl($path);

        return $expected && $this->sameEndpoint($url, $expected)
            ? $path
            : null;
    }

    private function encodeWebp(string $contents): string
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')) {
            throw new RuntimeException('WebP image support is unavailable.');
        }

        $image = @imagecreatefromstring($contents);
        if ($image === false) {
            throw new UploadValidationException('The avatar image is invalid.');
        }

        try {
            ob_start();
            $success = imagewebp($image, null, 88);
            $encoded = ob_get_clean();
        } finally {
            imagedestroy($image);
        }

        if (!$success || !is_string($encoded) || $encoded === '') {
            throw new RuntimeException('Unable to encode the avatar.');
        }

        return $encoded;
    }

    private function sameEndpoint(string $left, string $right): bool
    {
        foreach (['scheme', 'host', 'port', 'path'] as $part) {
            if (
                parse_url($left, constant('PHP_URL_' . strtoupper($part)))
                !== parse_url($right, constant('PHP_URL_' . strtoupper($part)))
            ) {
                return false;
            }
        }

        return true;
    }

    private function deletePath(string $path): void
    {
        try {
            if ($this->cdn->fileExists('/' . ltrim($path, '/'))) {
                $this->cdn->delete('/' . ltrim($path, '/'));
            }
        } catch (Throwable) {
            // Avatar cleanup is best effort and must not break account updates.
        }
    }
}
