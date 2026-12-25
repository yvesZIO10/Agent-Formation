<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Infrastructure\ClaudeRelay;
use Conversation\Domain\Entities\ConversationMessageEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Stream;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\ConversationResource;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Proxies a file produced inside Anthropic's `code_execution` sandbox (Files API)
 * strictly to the owner of the conversation where that `file_id` appeared.
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/generated-files/[:fid]', method: RequestMethod::GET)]
class ConversationGeneratedFileRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    private const INLINE_PREFIXES = ['video/', 'audio/', 'image/'];

    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private ClaudeRelay $relay,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $conversation = $this->conversation($this->em, $request, $workspace);

        $fileId = trim((string) $request->getAttribute('fid'));
        if (preg_match('/\Afile_[A-Za-z0-9_-]{8,96}\z/', $fileId) !== 1) {
            throw new NotFoundException(param: 'fid');
        }

        // Strict isolation: only files actually referenced in this conversation's messages may be read.
        $found = false;
        $messages = $this->em->getRepository(ConversationMessageEntity::class)->findBy(['conversation' => $conversation]);
        foreach ($messages as $m) {
            $meta = ConversationResource::extractMetadata($m->getContent());
            foreach ($meta['generated_files'] as $gf) {
                if ($gf['file_id'] === $fileId) {
                    $found = true;
                    break 2;
                }
            }
        }
        if (!$found) {
            throw new NotFoundException(param: 'fid');
        }

        if (!$this->relay->isConfigured(false)) {
            throw new HttpException(message: "Claude n'est pas configuré sur cette plateforme.", statusCode: StatusCode::SERVICE_UNAVAILABLE);
        }

        try {
            $meta = $this->relay->fileMetadata($fileId);
            $res = $this->relay->downloadFile($fileId);
        } catch (Throwable) {
            throw new HttpException(message: 'Impossible de récupérer le fichier généré.', statusCode: StatusCode::BAD_GATEWAY);
        }
        if ($res->getStatusCode() !== 200) {
            throw new NotFoundException(param: 'fid');
        }

        $bytes = (string) $res->getBody();
        $rawName = is_string($meta['filename'] ?? null) ? basename($meta['filename']) : '';
        $safeName = str_replace(['"', "\r", "\n", '\\', '/'], '', $rawName) ?: ($fileId . '.bin');
        $mime = is_string($meta['mime_type'] ?? null) && $meta['mime_type'] !== ''
            ? $meta['mime_type']
            : ($res->getHeaderLine('Content-Type') ?: 'application/octet-stream');
        if ($mime === 'application/octet-stream') {
            $mime = match (strtolower(pathinfo($safeName, PATHINFO_EXTENSION))) {
                'mp4' => 'video/mp4',
                'webm' => 'video/webm',
                'wav' => 'audio/wav',
                'mp3' => 'audio/mpeg',
                'png' => 'image/png',
                'jpg', 'jpeg' => 'image/jpeg',
                'webp' => 'image/webp',
                'svg' => 'image/svg+xml',
                'pdf' => 'application/pdf',
                'csv' => 'text/csv; charset=utf-8',
                'json' => 'application/json; charset=utf-8',
                default => 'application/octet-stream',
            };
        }

        $download = ($request->getQueryParams()['download'] ?? '') === '1';
        $inline = !$download && (
            $mime === 'application/pdf'
            || array_filter(self::INLINE_PREFIXES, static fn(string $p): bool => str_starts_with($mime, $p)) !== []
        );

        $stream = new Stream('php://temp', 'wb+');
        $stream->write($bytes);
        $stream->rewind();

        return new Response($stream, StatusCode::OK, [
            'Content-Type' => $inline ? $mime : 'application/octet-stream',
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => sprintf('%s; filename="%s"; filename*=UTF-8\'\'%s', $inline ? 'inline' : 'attachment', preg_replace('/[^\x20-\x7E]/', '_', $safeName), rawurlencode($safeName)),
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
