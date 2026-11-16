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
#[Route(path: '/[uuid:id]/media/[uuid:mid]/[key|subtitles|guide|slides|steps|clips:part]', method: RequestMethod::GET)]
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
        return $this->serveMedia($this->asset($this->ac, $this->em, $request, catalogue: $this->catalogue), $request, $this->base($request));
    }
}
