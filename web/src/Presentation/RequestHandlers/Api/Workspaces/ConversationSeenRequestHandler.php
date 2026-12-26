<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Application\ConversationWorks;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** The page shows its creator what the agent came to: neither the bell nor an e-mail has to tell them (AgentAlerts). */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/seen', method: RequestMethod::POST)]
class ConversationSeenRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private ConversationWorks $works,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->works->seen($this->conversation($this->em, $request, $this->workspace($this->ac, $request)));

        return new EmptyResponse();
    }
}
