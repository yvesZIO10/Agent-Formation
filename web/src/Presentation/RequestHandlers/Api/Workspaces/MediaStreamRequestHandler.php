<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\CompanyLogos;
use Agent\Application\MediaPlayback;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Infrastructure\MediaStore;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Application\Catalogue;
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
#[Route(path: '/[uuid:id]/media/[uuid:mid]/[key|subtitles|guide|slides|steps|clips:part]', method: RequestMethod::GET)]
class MediaStreamRequestHandler extends MediaApi implements RequestHandlerInterface
{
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
        $asset = $this->asset($this->ac, $this->em, $request, catalogue: $this->catalogue);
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
        ] + (in_array($type, ['application/pdf', 'application/zip'], true)
            ? ['Content-Disposition' => 'attachment; filename="' . match ($part) {
                'slides' => 'diaporama.pdf',
                'steps' => 'captures.zip',
                'clips' => 'animations.zip',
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
