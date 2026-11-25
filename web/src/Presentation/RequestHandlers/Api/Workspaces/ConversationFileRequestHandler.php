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
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;

/**
 * Serves a private attachment of a conversation for image thumbnails, lightbox preview and downloads.
 * Strictly isolated to the conversation's owner inside their workspace.
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/files/[uuid:fid]', method: RequestMethod::GET)]
class ConversationFileRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    private const INLINE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'];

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

        $bytes = $this->attachments->contents($attachment);
        $mime = $attachment->getMediaType();
        $download = ($request->getQueryParams()['download'] ?? '') === '1';
        $inline = !$download && in_array($mime, self::INLINE_TYPES, true);
        $safeName = str_replace(['"', "\r", "\n", '\\'], '', $attachment->getName()) ?: 'fichier';

        $stream = new Stream('php://temp', 'wb+');
        $stream->write($bytes);
        $stream->rewind();

        return new Response($stream, StatusCode::OK, [
            'Content-Type' => $inline ? $mime : 'application/octet-stream',
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => ($inline ? 'inline' : 'attachment') . '; filename="' . $safeName . '"',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
