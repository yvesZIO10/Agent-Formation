<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Application\ConversationDocuments;
use Conversation\Domain\Entities\ConversationDocumentVersionEntity;
use Conversation\Domain\Entities\ConversationMessageEntity;
use Conversation\Domain\ValueObjects\MessageRole;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;

/** « Open in the canvas » on an answer of Claude: its text becomes a document of the thread. */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/documents', method: RequestMethod::POST)]
class ConversationDocumentsRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private ConversationDocuments $documents,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $conversation = $this->conversation($this->em, $request, $this->workspace($this->ac, $request));
        $id = (string) ($request->getParsedBody()->message_id ?? '');
        $message = preg_match('/^[0-9a-f-]{36}$/i', $id) ? $this->em->find(ConversationMessageEntity::class, new Id($id)) : null;
        if (!$message instanceof ConversationMessageEntity || $message->getConversation() !== $conversation || $message->getRole() !== MessageRole::ASSISTANT) {
            throw new NotFoundException(param: 'message_id');
        }

        $text = trim(implode("\n\n", array_map(
            static fn(array $block): string => (string) ($block['text'] ?? ''),
            array_filter($message->getContent(), static fn(array $block): bool => ($block['type'] ?? '') === 'text'),
        )));
        // The first heading names it, else the thread.
        $title = preg_match('/^#{1,3}\s+(.+)$/m', $text, $m) ? $m[1] : $conversation->getTitle();
        $version = $this->documents->create($conversation, $title, mb_strcut($text, 0, ConversationDocuments::MAX_BYTES), ConversationDocumentVersionEntity::SOURCE_ASSISTANT);

        return new JsonResponse(['data' => ConversationDocuments::view($version, withContent: false)], StatusCode::CREATED);
    }
}
