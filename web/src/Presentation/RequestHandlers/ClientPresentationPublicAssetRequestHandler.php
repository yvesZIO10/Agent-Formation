<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use ClientPresentation\Application\Services\ClientPresentationPublicAccess;
use ClientPresentation\Domain\Exceptions\ClientPresentationNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Easy\Router\Priority;
use File\Domain\Exceptions\FileNotFoundException;
use File\Domain\Repositories\FileRepositoryInterface;
use File\Infrastructure\FileService;
use Laminas\Diactoros\Stream;
use Presentation\Response\JsonResponse;
use Presentation\Response\RedirectResponse;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\FileSystem\CdnInterface;

#[Route(path: '/p/[:token]/assets/[:block_id]/[preview|thumbnail|download:kind]', method: RequestMethod::GET, priority: Priority::HIGH)]
class ClientPresentationPublicAssetRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationPublicAccess $publicAccess,
        private FileRepositoryInterface $files,
        private FileService $fileService,
        private CdnInterface $cdn,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $presentation = $this->presentations->ofPublicToken((string) $request->getAttribute('token'));
        } catch (ClientPresentationNotFoundException) {
            return $this->notFound();
        }

        if (!$presentation->isPubliclyReadable()) {
            return new JsonResponse(['error' => 'Presentation link is not active.'], StatusCode::FORBIDDEN, ['Cache-Control' => 'no-store']);
        }

        $blockId = (string) $request->getAttribute('block_id');
        $kind = (string) $request->getAttribute('kind');
        $signature = trim((string) ($request->getQueryParams()['s'] ?? ''));
        $expires = (int) ($request->getQueryParams()['e'] ?? 0);
        $block = $this->publicAccess->assetBlock($presentation, $blockId);
        if (!$block) {
            return $this->notFound();
        }

        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        $fileId = $this->publicAccess->fileIdForKind($data, $kind);
        if (!$fileId || !$this->publicAccess->signatureMatches($presentation, $blockId, $kind, $fileId, $signature, $expires)) {
            return new JsonResponse(['error' => 'Invalid presentation asset signature.'], StatusCode::FORBIDDEN, ['Cache-Control' => 'no-store']);
        }

        try {
            $file = $this->files->ofId(new Id($fileId));
        } catch (FileNotFoundException) {
            return $this->notFound();
        }

        // A signed block only proves the presentation names this file id: a
        // member could have written another workspace's id into a block. Only
        // the files of the publishing workspace are served (C2-32).
        if (!$this->isOwnedByWorkspace($presentation->getWorkspace()->getId(), $file->getId())) {
            return $this->notFound();
        }

        if ($file->getStorage()->value === $this->cdn->getAdapterLookupKey()) {
            $url = $this->cdn->getUrl($file->getObjectKey()->value);
            if ($this->publicAccess->isPublicRemoteUrl($url)) {
                return new RedirectResponse($url, StatusCode::FOUND, ['Cache-Control' => 'private, max-age=300']);
            }
        }

        // ponytail: the whole file is read for each request, a byte range included; stream from storage if videos grow.
        $contents = $this->fileService->getFileContents($file);
        $size = strlen($contents);
        $headers = [
            'Cache-Control' => 'private, max-age=300',
            'Content-Disposition' => ($kind === 'download' ? 'attachment' : 'inline')
                . '; filename="' . basename($file->getObjectKey()->value) . '"',
            'Content-Type' => $this->mimeType($file->getExtension()),
            // A video is seekable only when its bytes can be asked in parts (e26: the client's video started over).
            'Accept-Ranges' => 'bytes',
        ];

        $range = self::range($request->getHeaderLine('Range'), $size);
        if ($range === false) {
            return new Response(new Stream('php://temp', 'wb+'), StatusCode::RANGE_NOT_SATISFIABLE, $headers + ['Content-Range' => 'bytes */' . $size]);
        }
        [$start, $end] = $range ?? [0, $size - 1];
        $part = $range === null ? $contents : substr($contents, $start, $end - $start + 1);

        $stream = new Stream('php://temp', 'wb+');
        $stream->write($part);
        $stream->rewind();

        return new Response(
            $stream,
            $range === null ? StatusCode::OK : StatusCode::PARTIAL_CONTENT,
            $headers + ['Content-Length' => (string) strlen($part)]
                + ($range === null ? [] : ['Content-Range' => 'bytes ' . $start . '-' . $end . '/' . $size])
        );
    }

    /**
     * One byte range asked by « Range: bytes=a-b », « a- » or « -n » (the last n bytes): null when none is
     * asked or it can't be read (the whole file is sent), false when it lies outside the file.
     *
     * @return null|false|array{int, int}
     */
    public static function range(string $header, int $size): null|false|array
    {
        if (!preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        if ($m[1] === '') {
            $start = max(0, $size - (int) $m[2]);
            $end = $size - 1;
        } else {
            $start = (int) $m[1];
            $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        }

        return $size === 0 || $start >= $size || $start > $end ? false : [$start, $end];
    }

    private function notFound(): JsonResponse
    {
        return new JsonResponse(['error' => 'Presentation asset not found.'], StatusCode::NOT_FOUND, ['Cache-Control' => 'no-store']);
    }

    private function mimeType(string $extension): string
    {
        return match (strtolower($extension)) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'mov' => 'video/quicktime',
            'pdf' => 'application/pdf',
            default => 'application/octet-stream',
        };
    }

    /**
     * Whether a library item or a source of the workspace references the
     * file: where every file of a presentation block comes from.
     */
    private function isOwnedByWorkspace(Id $workspace, Id $file): bool
    {
        $parameters = ['workspace' => $workspace->getValue()->getBytes(), 'file' => $file->getValue()->getBytes()];
        $connection = $this->entityManager->getConnection();

        return (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM library_item WHERE workspace_id = :workspace'
            . ' AND (output_file_id = :file OR input_file_id = :file OR cover_image_file_id = :file)',
            $parameters,
        ) + (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM data_unit WHERE workspace_id = :workspace AND file_id = :file',
            $parameters,
        ) > 0;
    }
}
