<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationFolderEntity;
use Conversation\Domain\Entities\ConversationMessageEntity;
use Conversation\Domain\Entities\ConversationToolCallEntity;
use Conversation\Domain\ValueObjects\MessageRole;
use Conversation\Domain\ValueObjects\MessageStatus;
use DateTimeInterface;

/**
 * A thread as the page shows it. Tool results go back to Claude, not to the
 * page: the page gets the calls with their status and result instead.
 */
final class ConversationResource
{
    /** @return array<string,mixed> */
    public static function summary(ConversationEntity $conversation): array
    {
        return [
            'id' => (string) $conversation->getId(),
            'title' => $conversation->getTitle(),
            'model' => $conversation->getModel(),
            'effort' => $conversation->getEffort(),
            'folder_id' => $conversation->getFolder() === null ? null : (string) $conversation->getFolder()->getId(),
            'pinned' => $conversation->getPinnedAt() !== null,
            'created_at' => $conversation->getCreatedAt()->format(DateTimeInterface::ATOM),
            'updated_at' => $conversation->getUpdatedAt()->format(DateTimeInterface::ATOM),
        ];
    }

    /** @return array<string,mixed> */
    public static function folder(ConversationFolderEntity $folder): array
    {
        return [
            'id' => (string) $folder->getId(),
            'name' => $folder->getName(),
            'created_at' => $folder->getCreatedAt()->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * @param list<ConversationMessageEntity> $messages
     * @param list<ConversationToolCallEntity> $calls
     * @param callable(ConversationToolCallEntity):array<string,mixed> $callView
     * @param callable(string):string $textSoFar The text written so far of an answer still streaming.
     * @param array<string,list<array<string,mixed>>> $files The files of each message, by its id.
     * @return array<string,mixed>
     */
    public static function thread(
        ConversationEntity $conversation,
        array $messages,
        array $calls,
        int $lastEvent,
        callable $callView,
        callable $textSoFar,
        array $files = [],
    ): array {
        $byMessage = [];
        foreach ($calls as $call) {
            $byMessage[(string) $call->getMessage()->getId()][] = $callView($call);
        }

        $visible = array_values(array_filter($messages, static fn(ConversationMessageEntity $m): bool => !$m->isToolResults()));

        return [
            ...self::summary($conversation),
            'running' => $conversation->getTurnStartedAt() !== null,
            // A tab reads the events after this one: nothing shown twice, nothing missed.
            'last_event' => $lastEvent,
            'messages' => array_map(static fn(ConversationMessageEntity $m): array => [
                'id' => (string) $m->getId(),
                'role' => $m->getRole()->value,
                'status' => $m->getStatus()->value,
                'text' => $m->getStatus() === MessageStatus::STREAMING
                    ? $textSoFar((string) $m->getId())
                    : implode('', array_map(
                        static fn(array $block): string => ($block['type'] ?? '') === 'text' ? (string) ($block['text'] ?? '') : '',
                        $m->getContent(),
                    )),
                'tool_calls' => $byMessage[(string) $m->getId()] ?? [],
                'files' => $files[(string) $m->getId()] ?? [],
                'feedback' => $m->getFeedback(),
                // Written by the platform when the agent finishes (ConversationTurns::note): no model wrote it.
                'note' => $m->getRole() === MessageRole::ASSISTANT && $m->getModel() === null && $m->getStatus() === MessageStatus::COMPLETE,
                'created_at' => $m->getCreatedAt()->format(DateTimeInterface::ATOM),
            ], $visible),
        ];
    }
}
