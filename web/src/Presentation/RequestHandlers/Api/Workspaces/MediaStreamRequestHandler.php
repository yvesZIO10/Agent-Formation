<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\CompanyLogos;
use Agent\Application\MediaPlayback;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Stream;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\Response;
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
#[Route(path: '/[uuid:id]/media/[uuid:mid]/[key|subtitles|guide:part]', method: RequestMethod::GET)]
class MediaStreamRequestHandler extends MediaApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private MediaPlayback $playback,
        private CompanyLogos $logos,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $asset = $this->asset($this->ac, $this->em, $request);
        $name = (string) $request->getAttribute('name');
        [$body, $type] = match ($request->getAttribute('part')) {
            'key' => [$this->playback->key($asset), 'application/octet-stream'],
            'subtitles' => [$this->playback->subtitles($asset), 'text/vtt; charset=utf-8'],
            'guide' => [$this->playback->guidePdf($asset, $this->logos->jpeg($asset->getWorkspace())), 'application/pdf'],
            default => [
                $name === 'master'
                    ? $this->playback->master($asset)
                    : ($this->playback->rendition($asset, $name, $this->base($request) . '/key') ?? throw new NotFoundException(param: 'name')),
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
        ] + ($type === 'application/pdf' ? ['Content-Disposition' => 'attachment; filename="guide.pdf"'] : []));
    }
}
