<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Application\VideoVisionJobs;
use Conversation\Domain\Entities\VideoVisionJobEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;

/**
 * Lists video vision jobs of a conversation (or reads one job's full structured dossier).
 * Strictly isolated to the conversation's owner inside their workspace.
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/video-jobs', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/video-jobs/[uuid:jid]', method: RequestMethod::GET)]
class ConversationVideoJobsRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private VideoVisionJobs $jobs,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $conversation = $this->conversation($this->em, $request, $workspace);

        $jid = $request->getAttribute('jid');
        if (is_string($jid) && $jid !== '') {
            $job = $this->em->find(VideoVisionJobEntity::class, new Id($jid));
            if (!$job instanceof VideoVisionJobEntity || $job->getConversation() !== $conversation) {
                throw new NotFoundException(param: 'jid');
            }

            return new JsonResponse([
                ...$job->toView(),
                'facts' => $job->getFacts(),
                'structured' => $job->getStructuredResult(),
                'markdown' => $job->getResultMarkdown(),
            ]);
        }

        return new JsonResponse([
            'data' => $this->jobs->forConversation($conversation),
        ]);
    }
}
