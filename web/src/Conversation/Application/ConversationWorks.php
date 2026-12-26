<?php

declare(strict_types=1);

namespace Conversation\Application;

use Ai\Application\AgentLimits;
use Ai\Domain\Exceptions\AgentStoppedException;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\ValueObjects\WorkStatus;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * The works of the agent (`conversation_work`), one open at a time in a thread, and who carries them. Plain SQL, and the
 * only writer: a request, the worker and the stop button act on the same row at the same moment.
 *
 * What makes a cut harmless: the process that carries a work holds a MySQL lock on the thread, which MySQL frees by
 * itself when that process dies. A work left `running` with its lock free has lost its process: the worker takes it up.
 */
class ConversationWorks
{
    /** Times a work is taken without moving forward before it is given up. */
    public const MAX_ATTEMPTS = 3;

    /** Seconds the worker leaves to the request that asked for the work, which carries it once its answer is sent. */
    public const HEAD_START = 5;

    /** Those a process has, or is to take: not all the active ones, some wait for helpers. */
    private const ACTIVE = "('queued', 'running')";

    /** Neither at work nor over: its creator says when it goes on. */
    public const HELD = ['paused', 'budget'];

    /** Seconds the page of the creator has to say that they saw what a work came to, before they are told elsewhere. */
    public const TOLD_AFTER = 60;

    /** What ends or suspends a work of the agent, not of a helper, is for its creator to know. */
    private const TELL = 'IF(EXISTS (SELECT 1 FROM conversation c WHERE c.id = conversation_work.conversation_id AND c.delegated_by_id IS NULL), NOW() + INTERVAL ' . self::TOLD_AFTER . ' SECOND, NULL)';

    private Connection $db;

    public function __construct(EntityManagerInterface $em, private AgentLimits $limits)
    {
        $this->db = $em->getConnection();
    }

    /** Alone in the thread until unlock(): nobody carries its work, nobody else writes in its past. */
    public function lock(ConversationEntity $conversation, int $seconds = 0): bool
    {
        return $this->lockBytes($conversation->getId()->getValue()->getBytes(), $seconds);
    }

    /** lock(), for what changes the past of a thread: not while the agent works in it. False: nothing is held. */
    public function lockAtRest(ConversationEntity $conversation): bool
    {
        if (!$this->lock($conversation)) {
            return false;
        }
        if (!$this->isActive($conversation)) {
            return true;
        }
        $this->unlock($conversation);

        return false;
    }

    public function unlock(ConversationEntity $conversation): void
    {
        $this->unlockBytes($conversation->getId()->getValue()->getBytes());
    }

    /**
     * There is something new in the thread for the agent: its open work goes on, or a new one starts.
     *
     * @param string $origin `resume` also takes up what an earlier work left undone; the others leave it there.
     * @param int $delay Seconds before the worker looks at it.
     * @return string The id of the work.
     * @throws AgentStoppedException
     */
    public function wake(ConversationEntity $conversation, UserEntity $user, string $origin, int $delay = 0): string
    {
        $thread = $conversation->getId()->getValue()->getBytes();
        $workspace = $conversation->getWorkspace()->getId();
        $this->limits->assertRunning($workspace);
        $budget = match (true) {
            $conversation->getDelegatedBy() !== null => null,
            // Woken by itself, the agent goes on with what was left to it: its creator alone gives it more.
            $origin === 'job' => $this->left($conversation),
            default => $this->limits->budget($workspace),
        };
        // What the one before came to is no news any more: the thread goes on.
        $this->seen($conversation);
        // The status last: MySQL sets the columns from left to right, each seeing the ones before it.
        $this->db->executeStatement(
            'INSERT INTO conversation_work (id, workspace_id, conversation_id, user_id, origin, credits_limit, start_position, status, is_open, available_at, created_at)'
                . " VALUES (?, ?, ?, ?, ?, ?, IF(? = 'resume', 0, (SELECT COALESCE(MAX(position), 0) FROM conversation_message WHERE conversation_id = ?)), 'queued', 1, NOW() + INTERVAL ? SECOND, NOW()) AS new"
                . ' ON DUPLICATE KEY UPDATE'
                . " credits_limit = IF(new.origin = 'job', conversation_work.credits_limit, conversation_work.credits_spent + new.credits_limit),"
                // The thread was cut: it goes on from there, and what comes next is not what an earlier work left.
                . " start_position = IF(new.origin = 'regenerate', new.start_position, conversation_work.start_position),"
                . ' woken = conversation_work.status IN ' . self::ACTIVE . ','
                // Stopped, then written to before the process saw the stop: it stops there, then reads.
                . " asked = IF(conversation_work.status IN " . self::ACTIVE . " AND conversation_work.asked IN ('stop', 'next'), 'next', NULL),"
                . ' user_id = IF(conversation_work.status IN ' . self::ACTIVE . ', conversation_work.user_id, new.user_id),'
                . ' attempts = IF(conversation_work.status IN ' . self::ACTIVE . ', conversation_work.attempts, 0),'
                . ' available_at = IF(conversation_work.status IN ' . self::ACTIVE . ', conversation_work.available_at, new.available_at),'
                . ' status = IF(conversation_work.status IN ' . self::ACTIVE . ", conversation_work.status, 'queued')",
            [(new Id())->getValue()->getBytes(), $workspace->getValue()->getBytes(), $thread, $user->getId()->getValue()->getBytes(), $origin, $budget, $origin, $thread, $delay],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY, ParameterType::INTEGER],
        );

        return (string) $this->open($thread);
    }

    /** The credits the agent may still take in this thread without a sign of its creator. */
    private function left(ConversationEntity $conversation): float
    {
        $last = $this->last($conversation);

        return ($last['limit'] ?? null) === null
            ? $this->limits->budget($conversation->getWorkspace()->getId())
            : max(0.0, $last['limit'] - $last['credits']);
    }

    /** Whether what woke the agent last in this thread is an hour or the end of a job, and its creator has asked for nothing there since. */
    public function isOnItsOwn(ConversationEntity $conversation): bool
    {
        return (bool) $this->db->fetchOne(
            "SELECT EXISTS (SELECT 1 FROM conversation_message WHERE conversation_id = ? AND position > ? AND content->>'$[0].woke' IN ('schedule', 'job'))",
            [$conversation->getId()->getValue()->getBytes(), $this->askedAt($conversation)],
            [ParameterType::BINARY, ParameterType::INTEGER],
        );
    }

    /** How many times the agent has used this tool in this thread since its creator asked for something there. */
    public function usesSinceAsked(ConversationEntity $conversation, string $tool): int
    {
        return (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM conversation_tool_call t JOIN conversation_message m ON m.id = t.message_id WHERE t.conversation_id = ? AND t.name = ? AND t.status = 'done' AND m.position > ?",
            [$conversation->getId()->getValue()->getBytes(), $tool, $this->askedAt($conversation)],
            [ParameterType::BINARY, ParameterType::STRING, ParameterType::INTEGER],
        );
    }

    /** The place in a thread of the last thing its creator asked: their words, written or aloud, or a relaunch (ConversationTurns::tell). */
    private function askedAt(ConversationEntity $conversation): int
    {
        return (int) $this->db->fetchOne(
            "SELECT COALESCE(MAX(position), 0) FROM conversation_message WHERE conversation_id = ?"
                . " AND IF(role = 'user', COALESCE(content->>'$[0].type', '') <> 'tool_result', COALESCE(content->>'$[0].woke', '') IN ('creator', 'voice'))",
            [$conversation->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
    }

    /**
     * The open work of a thread. It is changed by its id: a change by thread that finds no work locks the place of the
     * next one, which for a new thread is the place of every newer thread too. Two that start together wait for each other.
     */
    private function open(string $thread): ?string
    {
        $id = $this->db->fetchOne('SELECT BIN_TO_UUID(id) FROM conversation_work WHERE conversation_id = ? AND is_open = 1', [$thread], [ParameterType::BINARY]);

        return is_string($id) ? $id : null;
    }

    /**
     * The stop and pause buttons. The process that carries the work sees it within the second, wherever it runs. One that
     * waits for its turn, for the provider or for its helpers is to be taken at once, and ends as it is asked to. A work
     * that waits for the creator (a click, a pause) is closed by a stop, here.
     *
     * @return ?string The work a process has to see it in: none may be carrying it.
     */
    public function ask(ConversationEntity $conversation, string $what): ?string
    {
        $thread = $conversation->getId()->getValue()->getBytes();
        $work = $this->stir($thread, $what);
        if ($work === null && $what === 'stop') {
            $this->db->executeStatement(
                "UPDATE conversation_work SET status = 'stopped', is_open = NULL, finished_at = NOW()"
                    . ' WHERE id = UUID_TO_BIN(?) AND is_open = 1 AND status NOT IN ' . self::ACTIVE,
                [$this->open($thread)],
            );
        }

        return $work;
    }

    /**
     * The helpers of this thread have ended. Not wake(): a stop or a pause asked meanwhile holds, and a work already
     * over stays so.
     *
     * @return ?string The work that has their reports to read.
     */
    public function helped(ConversationEntity $conversation): ?string
    {
        return $this->stir($conversation->getId()->getValue()->getBytes(), null);
    }

    /**
     * The platform has something for the agent, and nobody may be there. Not wake(): a pause, a spent budget, helpers at
     * work and the emergency stop hold, and a stop does, or a budget that is all but spent, unless the creator had asked
     * for this very moment. It is in the thread, the agent reads it when it goes on.
     *
     * @param 'job'|'schedule' $origin
     * @return ?string The work that has it to read.
     */
    public function rouse(ConversationEntity $conversation, UserEntity $user, string $origin): ?string
    {
        $status = $this->last($conversation)['status'] ?? null;
        if (
            in_array($status, [WorkStatus::PAUSED, WorkStatus::BUDGET, WorkStatus::DELEGATED], true)
            || $this->limits->stoppedBy($conversation->getWorkspace()->getId()) !== null
            || ($origin === 'job' && ($status === WorkStatus::STOPPED || $this->left($conversation) <= 0.0))
        ) {
            return null;
        }

        return $this->stir($conversation->getId()->getValue()->getBytes(), null) ?? $this->wake($conversation, $user, $origin);
    }

    /** An active work is to be looked at now, for what is `asked` of it, or for something new to read. */
    private function stir(string $thread, ?string $asked): ?string
    {
        $id = $this->open($thread);
        $stirred = $id === null ? 0 : $this->db->executeStatement(
            // The status last, as in wake().
            'UPDATE conversation_work SET asked = COALESCE(?, asked), woken = 1, available_at = LEAST(available_at, NOW()),'
                . " attempts = IF(status = 'delegated', 0, attempts), status = IF(status = 'delegated', 'queued', status)"
                . " WHERE id = UUID_TO_BIN(?) AND is_open = 1 AND status IN ('queued', 'running', 'delegated')",
            [$asked, $id],
        );

        return $stirred === 0 ? null : $id;
    }

    /**
     * A work nobody carries: its request died before it began, or its process in the middle.
     *
     * @param ?list<string> $threads Among these threads only, by their ids in bytes.
     */
    public function due(?array $threads = null): ?string
    {
        if ($threads === []) {
            return null;
        }
        $id = $this->db->fetchOne(
            'SELECT BIN_TO_UUID(id) FROM conversation_work WHERE status IN ' . self::ACTIVE . ' AND is_open = 1 AND available_at <= NOW()'
                . ($threads === null ? '' : ' AND conversation_id IN (?)')
                . " AND IS_FREE_LOCK(CONCAT('conversation:', LOWER(HEX(conversation_id)))) = 1 ORDER BY available_at, id LIMIT 1",
            $threads === null ? [] : [$threads],
            $threads === null ? [] : [ArrayParameterType::BINARY],
        );

        return is_string($id) ? $id : null;
    }

    /** How many works nobody has taken for over a minute: the workers are down, or too few (AGENT_WORKERS). */
    public function late(): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM conversation_work WHERE status IN ' . self::ACTIVE . ' AND is_open = 1 AND available_at < NOW() - INTERVAL 1 MINUTE'
                . " AND IS_FREE_LOCK(CONCAT('conversation:', LOWER(HEX(conversation_id)))) = 1",
        );
    }

    /**
     * Takes a work for this process, until letGo(). Null: another process carries it, or it is over.
     *
     * @return array{conversation:string,user:string,attempts:int,start:int}|null
     */
    public function take(string $id): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT BIN_TO_UUID(conversation_id) AS conversation, BIN_TO_UUID(user_id) AS user, attempts, start_position, status'
                . ' FROM conversation_work WHERE id = UUID_TO_BIN(?) AND is_open = 1 AND status IN ' . self::ACTIVE,
            [$id],
        );
        // Queued, the process of the work before it may be letting the thread go at this very moment.
        if ($row === false || !$this->lockBytes(Uuid::fromString($row['conversation'])->getBytes(), $row['status'] === 'queued' ? 2 : 0)) {
            return null;
        }
        $taken = $this->db->executeStatement(
            "UPDATE conversation_work SET status = 'running', attempts = attempts + 1, notify_at = NULL WHERE id = UUID_TO_BIN(?) AND is_open = 1 AND status IN " . self::ACTIVE,
            [$id],
        );
        if ($taken === 0) {
            $this->letGo($row['conversation']);

            return null;
        }

        return ['conversation' => $row['conversation'], 'user' => $row['user'], 'attempts' => (int) $row['attempts'] + 1, 'start' => (int) $row['start_position']];
    }

    public function letGo(string $conversationId): void
    {
        $this->unlockBytes(Uuid::fromString($conversationId)->getBytes());
    }

    /** About to read the thread: what is added from now on will be seen as new. False: the work is no longer running. */
    public function heard(string $id): bool
    {
        $this->db->executeStatement('UPDATE conversation_work SET woken = 0 WHERE id = UUID_TO_BIN(?)', [$id]);

        return $this->db->fetchOne('SELECT status FROM conversation_work WHERE id = UUID_TO_BIN(?)', [$id]) === 'running';
    }

    /** What the creator asked of the work meanwhile: `stop`, `pause`, `next`, or nothing. The emergency stop asks it of all. */
    public function asked(string $id): ?string
    {
        $work = $this->db->fetchAssociative('SELECT asked, BIN_TO_UUID(workspace_id) AS workspace FROM conversation_work WHERE id = UUID_TO_BIN(?)', [$id]);
        if ($work === false) {
            return null;
        }
        if ($work['asked'] !== 'stop' && $this->limits->stoppedBy(new Id((string) $work['workspace'])) !== null) {
            $this->db->executeStatement("UPDATE conversation_work SET asked = 'stop' WHERE id = UUID_TO_BIN(?)", [$id]);

            return 'stop';
        }

        return is_string($work['asked']) ? $work['asked'] : null;
    }

    /** Stopped where the creator said: what they wrote since is next. */
    public function goesOn(string $id): void
    {
        $this->db->executeStatement("UPDATE conversation_work SET asked = NULL WHERE id = UUID_TO_BIN(?) AND asked = 'next'", [$id]);
    }

    /** One more step done, and paid: its process may die now, it is not at fault. */
    public function advanced(string $id, float $credits, bool $answered): void
    {
        $this->db->executeStatement(
            'UPDATE conversation_work SET attempts = 0, rounds = rounds + ?, credits_spent = credits_spent + ? WHERE id = UUID_TO_BIN(?)',
            [$answered ? 1 : 0, $credits, $id],
            [ParameterType::INTEGER],
        );
    }

    /** Credits taken by a click or a try that failed: the work has not moved forward. */
    public function spent(ConversationEntity $conversation, float $credits): void
    {
        if ($credits > 0.0) {
            $this->db->executeStatement(
                'UPDATE conversation_work SET credits_spent = credits_spent + ? WHERE id = UUID_TO_BIN(?)',
                [$credits, $this->open($conversation->getId()->getValue()->getBytes())],
            );
        }
    }

    /**
     * Ends or suspends the work, unless something new came since it last looked: false, and it looks again.
     *
     * @param ?string $asked What the process has seen the creator ask, and answers with this.
     */
    public function settle(string $id, WorkStatus $status, ?string $asked = null): bool
    {
        return $this->db->executeStatement(
            'UPDATE conversation_work SET status = ?, is_open = ?, asked = NULL, finished_at = IF(? = 1, NULL, NOW()), notify_at = '
                // Stopped or paused, it is by the creator; handed to helpers, it is not over.
                . (in_array($status, [WorkStatus::DONE, WorkStatus::WAITING, WorkStatus::BUDGET], true) ? self::TELL : 'NULL')
                . " WHERE id = UUID_TO_BIN(?) AND status = 'running' AND woken = 0 AND asked <=> ?",
            [$status->value, $status->isOpen() ? 1 : null, $status->isOpen() ? 1 : 0, $id, $asked],
        ) === 1;
    }

    /** Whatever came meanwhile, this work is over. */
    public function fail(string $id): void
    {
        $this->db->executeStatement(
            "UPDATE conversation_work SET status = 'failed', is_open = NULL, asked = NULL, finished_at = NOW(), notify_at = " . self::TELL . ' WHERE id = UUID_TO_BIN(?) AND is_open = 1',
            [$id],
        );
    }

    /** The creator has the thread under their eyes: nothing of it is to be told elsewhere. */
    public function seen(ConversationEntity $conversation): void
    {
        $told = $this->db->fetchFirstColumn(
            'SELECT id FROM conversation_work WHERE conversation_id = ? AND notify_at IS NOT NULL',
            [$conversation->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        // By their ids, as in open().
        if ($told !== []) {
            $this->db->executeStatement('UPDATE conversation_work SET notify_at = NULL WHERE id IN (?)', [$told], [ArrayParameterType::BINARY]);
        }
    }

    /**
     * The threads of this person whose work waits for a sign of theirs, and why: one of HELD.
     *
     * @return array<string,string>
     */
    public function held(Id $workspace, Id $user): array
    {
        return $this->db->fetchAllKeyValue(
            'SELECT BIN_TO_UUID(w.conversation_id), w.status FROM conversation_work w JOIN conversation c ON c.id = w.conversation_id'
                . ' WHERE w.workspace_id = ? AND w.is_open = 1 AND w.status IN (?) AND c.owner_id = ? AND c.delegated_by_id IS NULL',
            [$workspace->getValue()->getBytes(), self::HELD, $user->getValue()->getBytes()],
            [ParameterType::BINARY, ArrayParameterType::STRING, ParameterType::BINARY],
        );
    }

    /** The platform wrote something in a thread at rest. At work, the agent will have it told with what it comes to. */
    public function news(ConversationEntity $conversation): void
    {
        $last = $this->last($conversation);
        if ($last !== null && !in_array($last['status'], [WorkStatus::QUEUED, WorkStatus::RUNNING, WorkStatus::DELEGATED], true)) {
            $this->db->executeStatement('UPDATE conversation_work SET notify_at = ' . self::TELL . ' WHERE id = UUID_TO_BIN(?)', [$last['id']]);
        }
    }

    /**
     * The threads whose creator did not see what came: given once, to one process.
     *
     * @return list<array{conversation:string,origin:string,status:WorkStatus,seconds:int,finished:?int}> `seconds`: how long the work took; `finished`: when, if it is over.
     */
    public function unseen(): array
    {
        $unseen = [];
        $rows = $this->db->fetchAllAssociative(
            'SELECT BIN_TO_UUID(id) AS id, BIN_TO_UUID(conversation_id) AS conversation, origin, status, notify_at,'
                . ' TIMESTAMPDIFF(SECOND, created_at, notify_at) - ' . self::TOLD_AFTER . ' AS seconds, UNIX_TIMESTAMP(finished_at) AS finished'
                . ' FROM conversation_work WHERE notify_at <= NOW() ORDER BY notify_at LIMIT 20',
        );
        foreach ($rows as $row) {
            if ($this->db->executeStatement('UPDATE conversation_work SET notify_at = NULL WHERE id = UUID_TO_BIN(?) AND notify_at = ?', [$row['id'], $row['notify_at']]) === 1) {
                $unseen[] = [
                    'conversation' => (string) $row['conversation'],
                    'origin' => (string) $row['origin'],
                    'status' => WorkStatus::from((string) $row['status']),
                    'seconds' => (int) $row['seconds'],
                    'finished' => $row['finished'] === null ? null : (int) $row['finished'],
                ];
            }
        }

        return $unseen;
    }

    /** The worker takes the same step again later. False: it was tried enough times. */
    public function postpone(string $id, int $seconds): bool
    {
        return $this->db->executeStatement(
            "UPDATE conversation_work SET status = 'queued', available_at = NOW() + INTERVAL ? SECOND"
                . " WHERE id = UUID_TO_BIN(?) AND status = 'running' AND attempts < ?",
            [$seconds, $id, self::MAX_ATTEMPTS],
            [ParameterType::INTEGER, ParameterType::STRING, ParameterType::INTEGER],
        ) === 1;
    }

    /**
     * The latest work of a thread, over or not: the open one, when there is one.
     *
     * @return array{id:string,status:WorkStatus,asked:?string,rounds:int,credits:float,limit:?float,unseen:bool}|null
     */
    public function last(ConversationEntity $conversation): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT BIN_TO_UUID(id) AS id, status, asked, rounds, credits_spent, credits_limit, notify_at FROM conversation_work'
                . ' WHERE conversation_id = ? ORDER BY is_open DESC, created_at DESC, id DESC LIMIT 1',
            [$conversation->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );

        return $row === false ? null : [
            'id' => (string) $row['id'],
            'status' => WorkStatus::from((string) $row['status']),
            'asked' => $row['asked'] === null ? null : (string) $row['asked'],
            'rounds' => (int) $row['rounds'],
            'credits' => (float) $row['credits_spent'],
            'limit' => $row['credits_limit'] === null ? null : (float) $row['credits_limit'],
            'unseen' => $row['notify_at'] !== null,
        ];
    }

    /**
     * Whether the agent is at work in this thread, itself or through its helpers, or about to be. Paused or stopped, it
     * still is as long as a helper ends what it has in hand, or as their reports are not in the thread.
     */
    public function isActive(ConversationEntity $conversation): bool
    {
        $thread = $conversation->getId()->getValue()->getBytes();
        $open = 'SELECT 1 FROM conversation c JOIN conversation_work w ON w.conversation_id = c.id AND w.is_open = 1 WHERE c.delegated_by_id = t.id';

        return (bool) $this->db->fetchOne(
            "SELECT EXISTS (SELECT 1 FROM conversation_work WHERE conversation_id = ? AND is_open = 1 AND status IN ('queued', 'running', 'delegated'))"
                . " OR EXISTS (SELECT 1 FROM conversation_tool_call t WHERE t.conversation_id = ? AND t.status = 'delegated'"
                . " AND (NOT EXISTS ($open) OR EXISTS ($open AND w.status IN " . self::ACTIVE . ')))',
            [$thread, $thread],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
    }

    private function lockBytes(string $conversation, int $seconds): bool
    {
        return (int) $this->db->fetchOne('SELECT GET_LOCK(?, ?)', ['conversation:' . bin2hex($conversation), $seconds]) === 1;
    }

    private function unlockBytes(string $conversation): void
    {
        $this->db->fetchOne('SELECT RELEASE_LOCK(?)', ['conversation:' . bin2hex($conversation)]);
    }
}
