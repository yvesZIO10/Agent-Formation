<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Application\AgentJournal;
use Conversation\Domain\Entities\AgentActionEntity;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;

/** The journal of the agent, the latest first: who manages the company reads it whole, a creator what was done for them. */
#[Route(path: '/[uuid:id]/agent-actions', method: RequestMethod::GET)]
class AgentActionsRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    private const PAGE = 50;

    public function __construct(private WorkspaceAccessControl $ac, private AgentJournal $journal)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $user = $this->user($request);
        $all = $this->ac->canManageWorkspace($user, $workspace);
        $before = $request->getQueryParams()['before'] ?? null;
        $lines = $this->journal->read($workspace, $all ? null : $user, is_string($before) && Uuid::isValid($before) ? new Id($before) : null, self::PAGE + 1);

        return new JsonResponse([
            'data' => array_map(static function (AgentActionEntity $a) use ($user): array {
                $mine = $a->getUser()?->getId()->equals($user->getId()) === true;
                // A thread is its creator's alone.
                $thread = $mine ? $a->getConversation() : null;

                return [
                    'id' => (string) $a->getId(),
                    'tool' => $a->getTool(),
                    'subject' => $a->getSubject(),
                    'status' => $a->getStatus()->value,
                    'confirmed' => $a->isConfirmed(),
                    'at' => $a->getCreatedAt()->format(DATE_ATOM),
                    'by' => $mine || $a->getUser() === null ? null : trim("{$a->getUser()->getFirstName()->value} {$a->getUser()->getLastName()->value}"),
                    'mine' => $mine,
                    'conversation_id' => $thread === null ? null : (string) $thread->getId(),
                    'conversation' => $thread?->getTitle(),
                ];
            }, array_slice($lines, 0, self::PAGE)),
            'has_more' => count($lines) > self::PAGE,
            'all' => $all,
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
