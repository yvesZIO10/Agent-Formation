<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\CompanyLogos;
use Agent\Application\MediaPlayback;
use Agent\Infrastructure\MediaStore;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Application\Catalogue;
use Easy\Http\Message\RequestMethod;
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

        return $this->serveMedia($asset, $request, $this->base($request));
    }

    private function serveSceneAsset(\Agent\Domain\Entities\MediaAssetEntity $media, string $name): ResponseInterface
    {
        $safe = strtolower(trim($name));
        if (preg_match('/\A[a-z0-9][a-z0-9_-]{0,60}\.(png|jpg|jpeg|webp|mp4)\z/', $safe) !== 1) {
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
