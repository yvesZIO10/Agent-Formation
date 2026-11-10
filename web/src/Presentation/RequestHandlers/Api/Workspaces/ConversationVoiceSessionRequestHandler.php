<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Infrastructure\RealtimeSessions;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/** The voice mode opens: a key of 60 seconds for OpenAI Realtime, never the key of the platform. */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/voice/session', method: RequestMethod::POST)]
class ConversationVoiceSessionRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private RealtimeSessions $sessions,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $conversation = $this->conversation($this->em, $request, $workspace);
        $this->ensureSubscribed($workspace);
        try {
            return new JsonResponse($this->sessions->mint($conversation));
        } catch (RuntimeException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::SERVICE_UNAVAILABLE,
                errorCode: 'voice_unavailable',
            );
        }
    }
}
