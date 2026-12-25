<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\FilmColorExports;
use Agent\Application\CompanyLogos;
use Agent\Application\MediaPlayback;
use Agent\Infrastructure\MediaStore;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Application\Catalogue;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Http\Message\CallbackStream;
use Presentation\Response\Response;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * What hls.js reads: the master playlist, a rendition's playlist with its
 * segments signed for five minutes, the key of the segments, the subtitles;
 * and the written guide as a PDF (lot 5, D).
 * Nothing is cached anywhere: the links expire, the key is never stored.
 */
#[Route(path: '/[uuid:id]/media/[uuid:mid]/hls/[:name]', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/media/[uuid:mid]/assets/[*:asset]', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/media/[uuid:mid]/[key|subtitles|guide|slides|steps|clips|download:part]', method: RequestMethod::GET)]
class MediaStreamRequestHandler extends MediaApi implements RequestHandlerInterface
{
    use ServesMedia;

    public function __construct(
        private FilmColorExports $colors,
        private WorkspaceAccessControl $ac,
        private Catalogue $catalogue,
        private EntityManagerInterface $em,
        private MediaPlayback $playback,
        private CompanyLogos $logos,
        private MediaStore $store,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $assetName = $request->getAttribute('asset');
        if (is_string($assetName) && $assetName !== '') {
            // Scene assets (generated visuals / stock photos) are previewed by the creator BEFORE final render.
            $asset = $this->asset($this->ac, $this->em, $request, ready: false);

            return $this->serveSceneAsset($asset, $assetName);
        }

        // Raw MP4 downloads, slides PDFs, step captures, and clip zips are creator deliverables only;
        // learners & marketplace buyers stream HLS, read subtitles, and download the learner PDF guide.
        $part = (string) $request->getAttribute('part');
        $creatorOnly = in_array($part, ['download', 'slides', 'steps', 'clips'], true);
        $asset = $this->asset($this->ac, $this->em, $request, catalogue: $creatorOnly ? null : $this->catalogue);

        if ($part === 'download' && ($request->getQueryParams()['format'] ?? null) === 'rgb') {
            // Keep the download on the authenticated origin. No storage address in browser history.
            $key = $this->colors->downloadKey($asset) ?? throw new NotFoundException(param: 'part');
            $range = $request->getHeaderLine('Range');
            $range = preg_match('/\Abytes=(?:\d+-\d*|-\d+)\z/', $range) ? $range : null;
            $object = $this->store->stream($key, $range);
            if ($object === null) {
                throw $range === null ? new NotFoundException(param: 'part')
                    : new HttpException(message: 'No such range.', statusCode: StatusCode::from(416));
            }
            $headers = [
                'Content-Type' => 'video/webm',
                'Content-Disposition' => 'attachment; filename="film-rvb.webm"',
                'Content-Length' => (string) $object['length'],
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
                'X-Accel-Buffering' => 'no',
                'Accept-Ranges' => 'bytes',
            ];
            if ($object['range'] !== null) {
                $headers['Content-Range'] = $object['range'];
            }

            // The default SAPI emitter casts a normal PSR stream to a string. Keep a multi-GB film
            // out of PHP memory, including when the user resumes a partially downloaded file.
            $body = $object['body'];
            $stream = new CallbackStream(static function () use ($body): string {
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

            return new Response($stream, $object['range'] === null ? StatusCode::OK : StatusCode::PARTIAL_CONTENT, $headers);
        }

        return $this->serveMedia($asset, $request, $this->base($request));
    }

    private function serveSceneAsset(\Agent\Domain\Entities\MediaAssetEntity $media, string $name): ResponseInterface
    {
        $safe = strtolower(trim($name));
        if (preg_match('/\A[a-z0-9][a-z0-9_-]{0,60}\.(png|jpg|jpeg|webp|mp4|mp3|wav|ogg|m4a)\z/', $safe) !== 1) {
            throw new \Presentation\Exceptions\NotFoundException(param: 'asset');
        }
        $stored = $media->getNarration()['assets'][$safe] ?? null;
        $key = is_array($stored) && is_string($stored['key'] ?? null) ? $stored['key'] : null;
        if ($key === null) {
            throw new \Presentation\Exceptions\NotFoundException(param: 'asset');
        }
        $bytes = $this->store->read($key);
        if ($bytes === '') {
            throw new \Presentation\Exceptions\NotFoundException(param: 'asset');
        }
        $ext = pathinfo($safe, PATHINFO_EXTENSION);
        $mime = match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'mp4' => 'video/mp4',
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'ogg' => 'audio/ogg',
            'm4a' => 'audio/mp4',
            default => 'image/png',
        };
        $stream = new \Laminas\Diactoros\Stream('php://temp', 'wb+');
        $stream->write($bytes);
        $stream->rewind();

        return new \Presentation\Response\Response($stream, \Easy\Http\Message\StatusCode::OK, [
            'Content-Type' => $mime,
            'Content-Length' => (string) strlen($bytes),
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
