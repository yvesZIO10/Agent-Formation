<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Application\ConversationAttachments;
use Conversation\Domain\Entities\ConversationAttachmentEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Stream;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Http\Message\CallbackStream;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;

/**
 * Serves a private attachment of a conversation for image thumbnails, video playback (streaming + Range),
 * lightbox preview and downloads. Strictly isolated to the conversation's owner inside their workspace.
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/files/[uuid:fid]', method: RequestMethod::GET)]
class ConversationFileRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    private const INLINE_TYPES = [
        'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf',
        'video/mp4', 'video/webm', 'video/quicktime', 'audio/mpeg', 'audio/mp4', 'audio/wav', 'audio/ogg',
    ];

    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private ConversationAttachments $attachments,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $conversation = $this->conversation($this->em, $request, $workspace);

        $attachment = $this->em->find(ConversationAttachmentEntity::class, new Id($request->getAttribute('fid')));
        if (!$attachment instanceof ConversationAttachmentEntity || $attachment->getConversation() !== $conversation) {
            throw new NotFoundException(param: 'fid');
        }

        $mime = $attachment->getMediaType();
        $download = ($request->getQueryParams()['download'] ?? '') === '1';
        $inline = !$download && in_array($mime, self::INLINE_TYPES, true);
        // Both forms: a name with accents is read in the second one, which the first one would lose (« download »).
        $safeName = str_replace(['"', "\r", "\n", '\\'], '', $attachment->getName()) ?: 'fichier';
        $disposition = sprintf('%s; filename="%s"; filename*=UTF-8\'\'%s', $inline ? 'inline' : 'attachment', preg_replace('/[^\x20-\x7E]/', '_', $safeName), rawurlencode($safeName));

        if ($this->attachments->isInMediaStore($attachment)) {
            $rawRange = trim($request->getHeaderLine('Range'));
            $range = $rawRange !== '' && preg_match('/\Abytes=\d*-\d*\z/', $rawRange) === 1 && $rawRange !== 'bytes=-'
                ? $rawRange
                : null;
            $streamed = $this->attachments->streamFromMediaStore($attachment, $range);
            if ($streamed === null) {
                if ($range !== null) {
                    throw new HttpException(message: 'No such range.', statusCode: StatusCode::from(416));
                }
                throw new NotFoundException(param: 'fid');
            }
            $headers = [
                'Content-Type' => $inline ? $mime : 'application/octet-stream',
                'Content-Length' => (string) $streamed['length'],
                'Content-Disposition' => $disposition,
                'Accept-Ranges' => 'bytes',
                'Cache-Control' => 'private, max-age=3600',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; sandbox",
            ];
            $status = StatusCode::OK;
            if ($streamed['range'] !== null) {
                $headers['Content-Range'] = $streamed['range'];
                $status = StatusCode::PARTIAL_CONTENT;
            }
            $body = $streamed['body'];
            if ($streamed['length'] > 16 * 1024 * 1024) {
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

            return new Response($body, $status, $headers);
        }

        $bytes = $this->attachments->contents($attachment);
        $stream = new Stream('php://temp', 'wb+');
        $stream->write($bytes);
        $stream->rewind();

        return new Response($stream, StatusCode::OK, [
            'Content-Type' => $inline ? $mime : 'application/octet-stream',
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => $disposition,
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
