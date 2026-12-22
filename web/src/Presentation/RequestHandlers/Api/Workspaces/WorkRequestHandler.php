<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\MediaPlayback;
use Agent\Application\TrainingRequests;
use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationToolCallEntity;
use Conversation\Domain\ValueObjects\ToolCallStatus;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * « En cours »: what is being made for the signed-in creator, over all their threads, and what waits for them.
 * One line by thread, from the same source as its progress card; the page sorts them (product/work.js).
 */
#[Route(path: '/[uuid:id]/work', method: RequestMethod::GET)]
class WorkRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    /** What is finished stays in sight a week, what waits a month. */
    private const SEEN = '-7 days';
    private const WAITING = '-30 days';
    private const MOST = 40;

    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private TrainingRequests $requests,
        private MediaPlayback $playback,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $user = $this->user($request);

        // The cards still waiting for a click, the oldest of each thread.
        $questions = [];
        $pending = $this->em->createQuery(
            'SELECT t, c FROM ' . ConversationToolCallEntity::class . ' t JOIN t.conversation c'
            . ' WHERE c.workspace = :workspace AND c.owner = :owner AND t.status = :pending AND t.createdAt > :since ORDER BY t.createdAt ASC',
        )
            ->setParameter('workspace', $workspace->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->setParameter('owner', $user->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->setParameter('pending', ToolCallStatus::PENDING->value)
            ->setParameter('since', new DateTimeImmutable(self::WAITING))
            ->setMaxResults(200)->getResult();
        foreach ($pending as $call) {
            $questions[(string) $call->getConversation()->getId()] ??= $call->getName();
        }

        /** @var list<ConversationEntity> $threads */
        $threads = $this->em->createQuery(
            'SELECT c, r FROM ' . ConversationEntity::class . ' c LEFT JOIN c.trainingRequest r'
            . ' WHERE c.workspace = :workspace AND c.owner = :owner AND c.updatedAt > :since'
            . ' AND (r.id.value IS NOT NULL OR c.turnStartedAt IS NOT NULL'
            . ' OR EXISTS (SELECT t.id.value FROM ' . ConversationToolCallEntity::class . ' t WHERE t.conversation = c AND t.status = :pending))'
            . ' ORDER BY c.updatedAt DESC',
        )
            ->setParameter('workspace', $workspace->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->setParameter('owner', $user->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->setParameter('pending', ToolCallStatus::PENDING->value)
            ->setParameter('since', new DateTimeImmutable(self::WAITING))
            ->setMaxResults(self::MOST)->getResult();

        $week = new DateTimeImmutable(self::SEEN);
        $lines = [];
        foreach ($threads as $thread) {
            $id = (string) $thread->getId();
            $training = $thread->getTrainingRequest();
            $line = [
                'id' => $id,
                'title' => $thread->getTitle(),
                'updated_at' => $thread->getUpdatedAt()->format(DateTimeInterface::ATOM),
                'running' => $thread->getTurnStartedAt() !== null,
                'question' => $questions[$id] ?? null,
                'request' => null,
            ];
            if ($training !== null) {
                $video = $this->playback->ofRequest($training);
                $summary = $video === null ? null : $this->playback->summary($video);
                $over = in_array($training->getStatus(), [TrainingRequestStatus::COMPLETED, TrainingRequestStatus::REJECTED, TrainingRequestStatus::FAILED], true)
                    && ($summary === null || in_array($summary['progress']['phase'] ?? null, [null, 'failed', 'cancelled', 'montage_failed'], true));
                if ($over && $line['question'] === null && !$line['running'] && $thread->getUpdatedAt() < $week) {
                    continue;
                }
                // The run and its steps cost several reads: only while there is a run to follow.
                $line['request'] = $over ? [
                    'id' => (string) $training->getId(),
                    'title' => $training->getTitle(),
                    'status' => $training->getStatus()->value,
                    'software' => $training->getSoftware()->value,
                    'execution_target' => $training->getExecutionTarget(),
                    'version' => $training->getCurrentScenario()?->getNumber(),
                    'rehearsed' => $training->isRehearsed(),
                    'run' => null,
                    'video' => $summary,
                ] : array_diff_key($this->requests->progress($training), ['steps' => 1, 'previews' => 1, 'prompt' => 1, 'pause' => 1]);
            }
            $lines[] = $line;
        }

        return new JsonResponse(['data' => $lines], headers: ['Cache-Control' => 'no-store']);
    }
}
