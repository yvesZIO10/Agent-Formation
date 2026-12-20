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

    /** @param array<string,mixed> $data */
    public function append(ConversationEntity $conversation, string $type, array $data = []): int
    {
        $this->db->executeStatement(
            'INSERT INTO conversation_event (workspace_id, conversation_id, type, data, created_at) VALUES (?, ?, ?, ?, NOW())',
            [
                $conversation->getWorkspace()->getId()->getValue()->getBytes(),
                $conversation->getId()->getValue()->getBytes(),
                $type,
                json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ],
            [ParameterType::BINARY, ParameterType::BINARY],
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
