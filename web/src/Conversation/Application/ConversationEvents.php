<?php

declare(strict_types=1);

namespace Conversation\Application;

use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The events of a thread, in the order of `seq`. The turn writes them as it
 * goes; any tab reads them, now or later: the stream is a view, never the
 * engine (Avatawork stopped the answer when the tab closed).
 *
 * The caller has checked that the conversation is the user's: these queries
 * still carry the workspace, so a slip cannot cross companies.
 */
class ConversationEvents
{
    private Connection $db;

    public function __construct(EntityManagerInterface $em)
    {
        $this->db = $em->getConnection();
    }

    /**
     * The row of the thread is locked first: the agent and a request write at once, and a `seq` seen before a lower one
     * is written would hide that one from the tab for good.
     *
     * No page reads the thread of a helper: what it does is told in one line on the call that asked for it.
     *
     * @param array<string,mixed> $data
     */
    public function append(ConversationEntity $conversation, string $type, array $data = []): int
    {
        $call = $conversation->getDelegatedBy();
        if ($call !== null) {
            $now = match (true) {
                $type === 'message' => ['status' => 'running', 'focus' => 'Réflexion…'],
                $type === 'finish' => ['status' => $data['status'] === 'complete' ? 'done' : $data['status']],
                $type === 'progress' && ($data['focus'] ?? '') !== '' => ['status' => 'running', 'focus' => $data['focus']],
                default => null,
            };
            if ($now !== null) {
                $this->append($call->getConversation(), 'agent-progress', ['message_id' => (string) $call->getMessage()->getId(), 'tool_use_id' => $call->getToolUseId(), 'agent' => (string) $conversation->getId()] + $now);
            }
            // Why it failed is part of its report (problem).
            if ($type !== 'error') {
                return 0;
            }
        }
        $this->db->executeStatement(
            'INSERT INTO conversation_event (workspace_id, conversation_id, type, data, created_at)'
                . ' SELECT workspace_id, id, ?, ?, NOW() FROM conversation WHERE id = ? FOR UPDATE',
            [
                $type,
                json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $conversation->getId()->getValue()->getBytes(),
            ],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY],
        );

        return (int) $this->db->lastInsertId();
    }

    /**
     * Looks up a previously accepted user message for the same idempotency key in this thread.
     *
     * @return array{message_id:string,after:int}|null
     */
    public function findIdempotentUserMessage(ConversationEntity $conversation, string $key): ?array
    {
        $row = $this->db->fetchAssociative(
            "SELECT seq, data FROM conversation_event"
                . " WHERE workspace_id = ? AND conversation_id = ? AND type = 'user-message'"
                . " AND JSON_UNQUOTE(JSON_EXTRACT(data, '$.idempotency_key')) = ?"
                . ' ORDER BY seq DESC LIMIT 1',
            [
                $conversation->getWorkspace()->getId()->getValue()->getBytes(),
                $conversation->getId()->getValue()->getBytes(),
                $key,
            ],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING],
        );
        if ($row === false) {
            return null;
        }
        $data = json_decode((string) $row['data'], true);
        $messageId = is_array($data) && is_string($data['message_id'] ?? null) ? $data['message_id'] : '';
        if ($messageId === '') {
            return null;
        }
        $after = is_array($data) && isset($data['after']) && is_numeric($data['after'])
            ? (int) $data['after']
            : max(0, ((int) $row['seq']) - 1);

        return ['message_id' => $messageId, 'after' => $after];
    }

    public function has(ConversationEntity $conversation, string $type): bool
    {
        return (bool) $this->db->fetchOne(
            'SELECT 1 FROM conversation_event WHERE workspace_id = ? AND conversation_id = ? AND type = ? LIMIT 1',
            [
                $conversation->getWorkspace()->getId()->getValue()->getBytes(),
                $conversation->getId()->getValue()->getBytes(),
                $type,
            ],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING],
        );
    }

    /** Why the agent last failed in this thread, in the words its page was given. */
    public function problem(ConversationEntity $conversation): ?string
    {
        return $this->latest($conversation, 'error', 'message');
    }

    /** Who stopped the agents while one was at work in this thread. Null: its creator stopped it. */
    public function stoppedBy(ConversationEntity $conversation): ?string
    {
        return $this->latest($conversation, 'finish', 'by');
    }

    private function latest(ConversationEntity $conversation, string $type, string $field): ?string
    {
        $said = $this->db->fetchOne(
            'SELECT JSON_UNQUOTE(JSON_EXTRACT(data, ?)) FROM conversation_event'
                . ' WHERE workspace_id = ? AND conversation_id = ? AND type = ? ORDER BY seq DESC LIMIT 1',
            [
                "$.$field",
                $conversation->getWorkspace()->getId()->getValue()->getBytes(),
                $conversation->getId()->getValue()->getBytes(),
                $type,
            ],
            [ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING],
        );

        return is_string($said) ? $said : null;
    }

    /** @return list<array{seq:int,type:string,data:array<string,mixed>}> */
    public function after(ConversationEntity $conversation, int $seq, int $limit = 500): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT seq, type, data FROM conversation_event'
                . ' WHERE workspace_id = ? AND conversation_id = ? AND seq > ? ORDER BY seq LIMIT ' . max(1, $limit),
            [
                $conversation->getWorkspace()->getId()->getValue()->getBytes(),
                $conversation->getId()->getValue()->getBytes(),
                $seq,
            ],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::INTEGER],
        );

        return array_map(static fn(array $row): array => [
            'seq' => (int) $row['seq'],
            'type' => (string) $row['type'],
            'data' => json_decode((string) $row['data'], true, flags: JSON_THROW_ON_ERROR),
        ], $rows);
    }

    /**
     * The text an answer still being written has so far, up to `$seq`: a tab
     * that comes back mid-answer shows it, then reads on from `$seq`.
     */
    public function textSoFar(ConversationEntity $conversation, string $messageId, int $seq): string
    {
        $pieces = $this->db->fetchFirstColumn(
            "SELECT JSON_UNQUOTE(JSON_EXTRACT(data, '$.text')) FROM conversation_event"
                . " WHERE workspace_id = ? AND conversation_id = ? AND seq <= ? AND type = 'text-delta'"
                . " AND JSON_UNQUOTE(JSON_EXTRACT(data, '$.message_id')) = ? ORDER BY seq",
            [
                $conversation->getWorkspace()->getId()->getValue()->getBytes(),
                $conversation->getId()->getValue()->getBytes(),
                $seq,
                $messageId,
            ],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::INTEGER, ParameterType::STRING],
        );

        return implode('', $pieces);
    }

    /** The streamed Extended Thinking text so far for an answer still in progress. */
    public function thinkingSoFar(ConversationEntity $conversation, string $messageId, int $seq): string
    {
        $pieces = $this->db->fetchFirstColumn(
            "SELECT JSON_UNQUOTE(JSON_EXTRACT(data, '$.text')) FROM conversation_event"
                . " WHERE workspace_id = ? AND conversation_id = ? AND seq <= ? AND type = 'thinking-delta'"
                . " AND JSON_UNQUOTE(JSON_EXTRACT(data, '$.message_id')) = ? ORDER BY seq",
            [
                $conversation->getWorkspace()->getId()->getValue()->getBytes(),
                $conversation->getId()->getValue()->getBytes(),
                $seq,
                $messageId,
            ],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::INTEGER, ParameterType::STRING],
        );

        return implode('', $pieces);
    }

    public function last(ConversationEntity $conversation): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COALESCE(MAX(seq), 0) FROM conversation_event WHERE workspace_id = ? AND conversation_id = ?',
            [$conversation->getWorkspace()->getId()->getValue()->getBytes(), $conversation->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
    }
}
