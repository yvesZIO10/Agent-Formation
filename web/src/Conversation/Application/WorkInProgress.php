<?php

declare(strict_types=1);

namespace Conversation\Application;

use Agent\Application\MediaPlayback;
use Agent\Application\TrainingRequests;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationToolCallEntity;
use Conversation\Domain\Entities\ConversationWorkEntity;
use Conversation\Domain\ValueObjects\ToolCallStatus;
use Conversation\Domain\ValueObjects\WorkStatus;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What is being made for a creator, over all their threads, and what waits for them: one line by thread, from the same
 * source as its progress card. The page « En cours » sorts these lines, the agent reads them (ConversationContext).
 */
class WorkInProgress
{
    /** What is finished stays in sight a week, what waits a month. */
    private const SEEN = '-7 days';
    private const WAITING = '-30 days';
    private const MOST = 40;

    public function __construct(
        private EntityManagerInterface $em,
        private ConversationWorks $works,
        private TrainingRequests $requests,
        private MediaPlayback $playback,
    ) {
    }

    /** @return list<array<string,mixed>> */
    public function of(WorkspaceEntity $workspace, UserEntity $user): array
    {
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
            . ' WHERE c.workspace = :workspace AND c.owner = :owner AND c.delegatedBy IS NULL AND c.updatedAt > :since'
            . ' AND (r.id.value IS NOT NULL'
            . ' OR EXISTS (SELECT w.id.value FROM ' . ConversationWorkEntity::class . ' w WHERE w.conversation = c AND w.open = true AND w.status IN (:active))'
            . ' OR EXISTS (SELECT t.id.value FROM ' . ConversationToolCallEntity::class . ' t WHERE t.conversation = c AND t.status = :pending))'
            . ' ORDER BY c.updatedAt DESC',
        )
            ->setParameter('workspace', $workspace->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->setParameter('owner', $user->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->setParameter('pending', ToolCallStatus::PENDING->value)
            ->setParameter('active', [WorkStatus::QUEUED->value, WorkStatus::RUNNING->value, WorkStatus::DELEGATED->value, ...ConversationWorks::HELD])
            ->setParameter('since', new DateTimeImmutable(self::WAITING))
            ->setMaxResults(self::MOST)->getResult();

        $week = new DateTimeImmutable(self::SEEN);
        $held = $this->works->held($workspace->getId(), $user->getId());
        $lines = [];
        foreach ($threads as $thread) {
            $id = (string) $thread->getId();
            $training = $thread->getTrainingRequest();
            $line = [
                'id' => $id,
                'title' => $thread->getTitle(),
                'updated_at' => $thread->getUpdatedAt()->format(DateTimeInterface::ATOM),
                'running' => $this->works->isActive($thread),
                'question' => $questions[$id] ?? null,
                'held' => $held[$id] ?? null,
                'request' => null,
            ];
            if ($training !== null) {
                $video = $this->playback->ofRequest($training);
                $summary = $video === null ? null : $this->playback->summary($video);
                $over = MediaPlayback::isOver($training, $summary['progress'] ?? null);
                if ($over && $line['question'] === null && $line['held'] === null && !$line['running'] && $thread->getUpdatedAt() < $week) {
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

        return $lines;
    }
}
