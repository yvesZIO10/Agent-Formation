<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Domain\Entities\MediaAssetEntity;
use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\Stream;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * What hls.js reads of a video, once whoever asks may read it: the company (MediaStreamRequestHandler), or anyone
 * for a lesson open to all on the market place (lot 6, palier 6, PR 2). The class holds $playback, $logos, $store.
 */
trait ServesMedia
{
    /** A part of a video readable here, under the address $base. */
    private function serveMedia(MediaAssetEntity $asset, ServerRequestInterface $request, string $base): ResponseInterface
    {
        $name = (string) $request->getAttribute('name');
        $documents = $asset->getPresentation()['documents'] ?? [];
        $part = (string) $request->getAttribute('part');
        [$body, $type] = match ($part) {
            'key' => [$this->playback->key($asset), 'application/octet-stream'],
            'subtitles' => [$this->playback->subtitles($asset), 'text/vtt; charset=utf-8'],
            // The staged guide once rendered (retours du 10/11); until then, the one the platform draws.
            'guide' => [
                isset($documents['guide_pdf'])
                    ? $this->store->read($asset->prefix() . 'hls/' . $documents['guide_pdf'])
                    : $this->playback->guidePdf($asset, $this->logos->jpeg($asset->getWorkspace())),
                'application/pdf',
            ],
            'slides' => [
                isset($documents['slides_pdf']) ? $this->store->read($asset->prefix() . 'hls/' . $documents['slides_pdf']) : throw new NotFoundException(param: 'part'),
                'application/pdf',
            ],
            'steps' => [$this->zip($asset, $documents['steps_png'] ?? [], 'png'), 'application/zip'],
            'clips' => [$this->zip($asset, $documents['clips_mp4'] ?? [], 'mp4'), 'application/zip'],
            'download' => [
                is_string($asset->getOutput()['mp4'] ?? null)
                    ? $this->store->read($asset->prefix() . 'hls/' . $asset->getOutput()['mp4'])
                    : throw new NotFoundException(param: 'part'),
                'video/mp4',
            ],
            default => [
                $name === 'master'
                    ? $this->playback->master($asset)
                    : ($this->playback->rendition($asset, $name, $base . '/key') ?? throw new NotFoundException(param: 'name')),
                'application/vnd.apple.mpegurl',
            ],
        };

        $stream = new Stream('php://temp', 'wb+');
        $stream->write($body);
        $stream->rewind();

        return new Response($stream, StatusCode::OK, [
            'Content-Type' => $type,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ] + (in_array($type, ['application/pdf', 'application/zip', 'video/mp4'], true)
            ? ['Content-Disposition' => 'attachment; filename="' . match ($part) {
                'slides' => 'diaporama.pdf',
                'steps' => 'captures.zip',
                'clips' => 'animations.zip',
                'download' => (preg_replace('/[^a-z0-9]+/i', '-', trim($this->playback->tutorialTitle($asset))) ?: 'video') . '.mp4',
                default => 'guide.pdf',
            } . '"']
            : []));
    }

    /**
     * The rendered files of a kind, in a zip named by step: « etape-03.png ».
     *
     * @param mixed $files by step
     */
    private function zip(MediaAssetEntity $asset, mixed $files, string $extension): string
    {
        if (!is_array($files) || $files === []) {
            throw new NotFoundException(param: 'part');
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'zip');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        ksort($files, SORT_NUMERIC);
        foreach ($files as $step => $name) {
            $zip->addFromString(sprintf('etape-%02d.%s', (int) $step, $extension), $this->store->read($asset->prefix() . 'hls/' . $name));
        }
        $zip->close();
        $body = (string) file_get_contents($path);
        unlink($path);

        return $body;
    }
}
