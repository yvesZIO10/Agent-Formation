<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\Stream;
use Learning\Domain\Entities\CourseFileEntity;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Http\Message\CallbackStream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * A file of a course read back, once whoever asks may read it: the company (CourseFilesRequestHandler), or anyone
 * for a lesson open to all on the market place (lot 6, palier 6, PR 2). The class holds $files and $videos.
 */
trait ServesCourseFiles
{
    /**
     * A prepared video, as a tutorial is played: the playlist of its heights,
     * one height with its segments signed, the key of the segments. Nothing is
     * cached: the links expire, the key is never stored.
     */
    private function stream(CourseFileEntity $file, ServerRequestInterface $request): ResponseInterface
    {
        if ($file->getKind() !== CourseFileEntity::VIDEO || !$file->isReady()) {
            throw new NotFoundException(param: 'zid');
        }
        $name = (string) $request->getAttribute('name');
        $base = preg_replace('#/(hls/[^/]+|key)$#', '', $request->getUri()->getPath());
        [$body, $type] = match (true) {
            $name === '' => [$this->videos->key($file), 'application/octet-stream'],
            $name === 'master' => [$this->videos->master($file), 'application/vnd.apple.mpegurl'],
            default => [
                $this->videos->rendition($file, $name, $base . '/key') ?? throw new NotFoundException(param: 'name'),
                'application/vnd.apple.mpegurl',
            ],
        };
        $stream = new Stream('php://temp', 'wb+');
        $stream->write($body);
        $stream->rewind();

        return new Response($stream, 200, [
            'Content-Type' => $type,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    /**
     * The bytes of a file, whole or the range a player asks for. An audio and
     * a PDF are shown in the page; anything else is a download, shut in a
     * sandbox should a browser open it all the same.
     */
    private function content(CourseFileEntity $file, ServerRequestInterface $request): ResponseInterface
    {
        // A video is played by its playlists, never handed over whole.
        if (!$file->isReady() || $file->getKind() === CourseFileEntity::VIDEO) {
            throw new NotFoundException(param: 'zid');
        }
        $range = $request->getHeaderLine('Range');
        $range = preg_match('/^bytes=\d*-\d*$/', $range) === 1 && $range !== 'bytes=-' ? $range : null;
        $object = $this->files->read($file, $range);
        if ($object === null) {
            if ($range === null) {
                throw new NotFoundException(param: 'zid');
            }
            throw new HttpException(message: 'No such range.', statusCode: StatusCode::from(416));
        }

        $inline = $file->getKind() !== CourseFileEntity::ATTACHMENT && !isset($request->getQueryParams()['download']);
        $name = rawurlencode($file->getName());
        $headers = [
            'Content-Type' => $file->getKind() === CourseFileEntity::ATTACHMENT ? 'application/octet-stream' : (string) $file->getMime(),
            'Content-Length' => (string) $object['length'],
            'Content-Disposition' => ($inline ? 'inline' : 'attachment') . "; filename*=UTF-8''$name",
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            // A file of a course runs nothing and calls nothing; only this site may frame it.
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'self'" . ($inline ? '' : '; sandbox'),
        ];
        if ($object['range'] !== null) {
            $headers['Content-Range'] = $object['range'];
        }
        $body = $object['body'];
        if ($object['length'] > 16 * 1024 * 1024) {
            $headers['X-Accel-Buffering'] = 'no';
            $body = new CallbackStream(static function () use ($body): string {
                try {
                    while (!$body->eof() && !connection_aborted()) {
                        $chunk = $body->read(262144);
                        if ($chunk === '') {
                            break;
                        }
                        echo $chunk;
                        flush();
                    }
                } finally {
                    $body->close();
                }

                return '';
            });
        }

        return new Response($body, $object['range'] !== null ? 206 : 200, $headers);
    }
}
