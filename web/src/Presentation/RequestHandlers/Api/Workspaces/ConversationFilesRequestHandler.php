<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Application\ConversationAttachments;
use Conversation\Application\ConversationTurns;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * A file dropped in the composer, any format, one per request. It waits for
 * the message that sends it; Claude reads it then.
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/files', method: RequestMethod::POST)]
class ConversationFilesRequestHandler extends ConversationApi implements RequestHandlerInterface
{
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
        $this->ensureSubscribed($workspace);

        $file = $request->getUploadedFiles()['file'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
            throw new ValidationException('A file is expected.', 'file');
        }
        if (($file->getSize() ?? 0) > ConversationAttachments::MAX_BYTES) {
            throw new ValidationException('This file is too large.', 'file');
        }
        $contents = (string) $file->getStream();
        if ($contents === '' || strlen($contents) > ConversationAttachments::MAX_BYTES) {
            throw new ValidationException('This file is empty or too large.', 'file');
        }
        $name = basename(str_replace('\\', '/', trim((string) $file->getClientFilename()))) ?: 'fichier';

        $attachment = $this->attachments->store($conversation, $name, $contents);

        return new JsonResponse(ConversationTurns::fileView($attachment), StatusCode::CREATED);
    }
}
