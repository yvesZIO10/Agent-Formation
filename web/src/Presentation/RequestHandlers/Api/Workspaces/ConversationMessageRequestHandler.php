<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Domain\Entities\ConversationMessageEntity;
use Conversation\Domain\ValueObjects\MessageRole;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;

/** The thumb of the creator on an answer: what serves, later, to improve the agent. */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/messages/[uuid:mid]', method: RequestMethod::PATCH)]
class ConversationMessageRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private EntityManagerInterface $em,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $conversation = $this->conversation($this->em, $request, $this->workspace($this->ac, $request));
        $message = $this->em->find(ConversationMessageEntity::class, new Id($request->getAttribute('mid')));
        if (!$message instanceof ConversationMessageEntity || $message->getConversation() !== $conversation || $message->getRole() !== MessageRole::ASSISTANT) {
            throw new NotFoundException(param: 'mid');
        }
        $this->validator->validateRequest($request, ['feedback' => 'nullable|string|in:up,down']);
        $message->rate($request->getParsedBody()->feedback ?? null);

        return new JsonResponse(['id' => (string) $message->getId(), 'feedback' => $message->getFeedback()]);
    }
}
