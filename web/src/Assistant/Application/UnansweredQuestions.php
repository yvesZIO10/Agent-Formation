<?php

declare(strict_types=1);

namespace Assistant\Application;

use Agent\Infrastructure\ClaudeRelay;
use Ai\Application\LlmGateway;
use Assistant\Infrastructure\Embeddings;
use Cron\Domain\Events\CronEvent;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Easy\Container\Attributes\Inject;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The questions the assistant could not answer, for the creators (lot 7, PR 3): each one put by Haiku in the group
 * that asks the same thing, said otherwise (the founder's choice), each group an idea of tutorial; those still
 * open, and those a tutorial was asked for. Who asked is shown only if the company chose it.
 */
final class UnansweredQuestions
{
    public const ACTIONS = ['request' => 'requested', 'dismiss' => 'dismissed', 'reopen' => null];
    public const MODEL = 'claude-haiku-5-5';
    /**
     * Without Claude, two questions this close in meaning are said again in other words (cosine of
     * text-embedding-3-small). Measured on 18/11: « je pose un congé » / « des jours de congé payé » 0.77; but
     * « exporter la paie » / « imprimer la fiche de paie » 0.68, two needs, and « congé » / « vacances » 0.58, one
     * need, below « congé » / « maladie » 0.60: no threshold tells them apart, Haiku does.
     */
    private const ALIKE = 0.75;
    private const DAYS = 180;
    private const MAX = 1000;
    private const PHRASINGS = 4;
    /** The groups shown to Haiku: the latest ones. */
    private const CANDIDATES = 30;
    private const PER_RUN = 20;

    public function __construct(
        private Connection $db,
        private ClaudeRelay $relay,
        #[Inject('config.dirs.root')]
        private string $root,
        private ?LlmGateway $llm = null,
        private ?LoggerInterface $logger = null,
        private ?WorkspaceScope $scope = null,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        $this->assign();
    }

    /**
     * The questions left unanswered not in a group yet, each put in one: the group Haiku says asks the same thing,
     * or a group of its own. A question that joins a group a tutorial was asked for waits with it.
     */
    public function assign(): void
    {
        $pending = $this->db->fetchAllAssociative(
            "SELECT id, workspace_id, question, embedding FROM learner_question WHERE status = 'unanswered' AND group_id IS NULL AND created_at >= ? ORDER BY created_at, id LIMIT " . self::PER_RUN,
            [(new DateTimeImmutable('-' . self::DAYS . ' days'))->format('Y-m-d H:i:s')],
        );
        foreach ($pending as $question) {
            $groups = $this->db->fetchAllAssociative(
                "SELECT q.group_id, SUBSTRING_INDEX(GROUP_CONCAT(q.question ORDER BY q.created_at DESC SEPARATOR '\n'), '\n', 3) AS questions, MAX(q.embedding) AS embedding,"
                    . " MAX(q.handled = 'requested') AS requested, MAX(q.created_at) AS last"
                    . " FROM learner_question q WHERE q.workspace_id = ? AND q.status = 'unanswered' AND q.group_id IS NOT NULL AND (q.handled IS NULL OR q.handled = 'requested')"
                    // The latest first; within a second, the ids (made in time order) decide.
                    . ' GROUP BY q.group_id ORDER BY last DESC, MAX(q.id) DESC LIMIT ' . self::CANDIDATES,
                [$question['workspace_id']],
                [ParameterType::BINARY],
            );
            // The cron works for every company: the one of the question pays Haiku (crédit unifié).
            $home = $groups === [] ? null : ($this->scope === null
                ? $this->choose($question, $groups)
                : $this->scope->within(new Id(Uuid::fromBytes($question['workspace_id'])->toString()), fn(): ?array => $this->choose($question, $groups)));
            $this->db->executeStatement(
                'UPDATE learner_question SET group_id = ?, handled = COALESCE(handled, ?), handled_at = COALESCE(handled_at, ?) WHERE id = ?',
                [$home['group_id'] ?? $question['id'], ($home['requested'] ?? 0) ? 'requested' : null, ($home['requested'] ?? 0) ? (new DateTimeImmutable())->format('Y-m-d H:i:s') : null, $question['id']],
                [ParameterType::BINARY, ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY],
            );
        }
    }

    /**
     * @return array{open: list<array<string,mixed>>, requested: list<array<string,mixed>>}
     */
    public function of(WorkspaceEntity $workspace): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT q.id, q.group_id, q.user_id, q.question, q.embedding, q.handled, q.created_at, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS name,"
                // A buyer of the market place is counted, never named (lot 7, PR 5).
                . " (q.user_id = w.owner_id OR EXISTS (SELECT 1 FROM workspace_membership m WHERE m.workspace_id = q.workspace_id AND m.user_id = q.user_id AND m.status = 'active')) AS member"
                . " FROM learner_question q JOIN user u ON u.id = q.user_id JOIN workspace w ON w.id = q.workspace_id WHERE q.workspace_id = ? AND q.status = 'unanswered'"
                . " AND (q.handled IS NULL OR q.handled = 'requested') AND q.created_at >= ? ORDER BY q.created_at DESC, q.id DESC LIMIT " . self::MAX,
            [$workspace->getId()->getValue()->getBytes(), (new DateTimeImmutable('-' . self::DAYS . ' days'))->format('Y-m-d H:i:s')],
            [ParameterType::BINARY],
        );
        $names = $workspace->showsAssistantNames();

        return [
            'open' => self::groups(array_values(array_filter($rows, static fn(array $r): bool => $r['handled'] === null)), $names),
            'requested' => self::groups(array_values(array_filter($rows, static fn(array $r): bool => $r['handled'] === 'requested')), $names),
        ];
    }

    /**
     * A tutorial asked for these questions, or them set aside, or opened again: only those of this company that the
     * assistant could not answer.
     *
     * @param list<string> $ids
     */
    public function handle(WorkspaceEntity $workspace, UserEntity $by, array $ids, string $action): int
    {
        if ($ids === [] || !array_key_exists($action, self::ACTIONS)) {
            return 0;
        }
        $handled = self::ACTIONS[$action];

        return $this->db->executeStatement(
            "UPDATE learner_question SET handled = ?, handled_at = ?, handled_by_id = ? WHERE workspace_id = ? AND status = 'unanswered' AND id IN (?)",
            [$handled, $handled === null ? null : (new DateTimeImmutable())->format('Y-m-d H:i:s'), $handled === null ? null : $by->getId()->getValue()->getBytes(), $workspace->getId()->getValue()->getBytes(), array_map(static fn(string $id): string => Uuid::fromString($id)->getBytes(), $ids)],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY, ArrayParameterType::BINARY],
        );
    }

    /**
     * The group that asks the same thing: Haiku's answer when Claude is configured; else the closest one in meaning,
     * only if it is said again in other words.
     *
     * @param array<string,mixed> $question
     * @param list<array<string,mixed>> $groups
     * @return array<string,mixed>|null
     */
    private function choose(array $question, array $groups): ?array
    {
        $canUseLlm = ($this->llm !== null && $this->llm->isConfiguredFor(null, LlmGateway::ROLE_FAST))
            || $this->relay->isConfigured();
        if ($canUseLlm) {
            try {
                $listed = [];
                foreach ($groups as $n => $group) {
                    $listed[] = ($n + 1) . '. ' . implode(' / ', array_map(static fn(string $q): string => "« $q »", explode("\n", (string) $group['questions'])));
                }
                $systemPrompt = (string) file_get_contents($this->root . '/resources/prompts/regroupement.md');
                $userPrompt = "<question>\n{$question['question']}\n</question>\n\n<groupes>\n" . implode("\n", $listed) . "\n</groupes>";

                if ($this->llm !== null && $this->llm->isConfiguredFor(null, LlmGateway::ROLE_FAST)) {
                    $res = $this->llm->complete(
                        [['role' => 'user', 'content' => $userPrompt]],
                        [
                            'role' => LlmGateway::ROLE_FAST,
                            'max_tokens' => 16,
                            'thinking' => ['type' => 'disabled'],
                            'system' => $systemPrompt,
                        ],
                    );
                    $text = $res['text'];
                } else {
                    $response = $this->relay->send((string) json_encode([
                        'model' => self::MODEL,
                        'max_tokens' => 10,
                        'thinking' => ['type' => 'disabled'],
                        'system' => $systemPrompt,
                        'messages' => [['role' => 'user', 'content' => $userPrompt]],
                    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                    $text = $response->getStatusCode() === 200
                        ? (string) (json_decode((string) $response->getBody(), true)['content'][0]['text'] ?? '')
                        : '';
                }
                if (preg_match('/\d+/', $text, $m) === 1) {
                    return $groups[(int) $m[0] - 1] ?? null;
                }
            } catch (Throwable $failed) {
                $this->logger?->warning('assistant_grouping_failed', ['reason' => $failed->getMessage()]);
            }
        }
        if ($question['embedding'] === null) {
            return null;
        }
        $vector = Embeddings::unpack((string) $question['embedding']);
        foreach ($groups as $group) {
            if ($group['embedding'] !== null && self::cosine($vector, Embeddings::unpack((string) $group['embedding'])) >= self::ALIKE) {
                return $group;
            }
        }

        return null;
    }

    /**
     * The questions gathered by their group, the latest first; one not put in a group yet stands alone.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private static function groups(array $rows, bool $names): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[(string) ($row['group_id'] ?? $row['id'])][] = $row;
        }

        return array_values(array_map(static function (array $rows) use ($names): array {
            $first = $rows[0];
            $phrasings = array_values(array_unique(array_map(static fn(array $r): string => (string) $r['question'], $rows)));

            return [
                'id' => Uuid::fromBytes($first['id'])->toString(),
                'question' => (string) $first['question'],
                'phrasings' => array_slice($phrasings, 1, self::PHRASINGS),
                'count' => count($rows),
                'people' => count(array_unique(array_column($rows, 'user_id'))),
                'names' => $names ? array_values(array_unique(array_column(array_filter($rows, static fn(array $r): bool => (bool) $r['member']), 'name'))) : null,
                'buyers' => count(array_unique(array_column(array_filter($rows, static fn(array $r): bool => !$r['member']), 'user_id'))),
                'last_at' => strtotime((string) $first['created_at']),
                'ids' => array_map(static fn(array $r): string => Uuid::fromBytes($r['id'])->toString(), $rows),
            ];
        }, $groups));
    }

    /**
     * @param list<float> $a
     * @param list<float> $b
     */
    private static function cosine(array $a, array $b): float
    {
        $dot = 0.0;
        $na = 0.0;
        $nb = 0.0;
        foreach ($a as $i => $x) {
            $y = $b[$i] ?? 0.0;
            $dot += $x * $y;
            $na += $x * $x;
            $nb += $y * $y;
        }

        return $na > 0 && $nb > 0 ? $dot / sqrt($na * $nb) : 0.0;
    }
}
