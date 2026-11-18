<?php

declare(strict_types=1);

namespace Assistant\Application;

use Assistant\Infrastructure\Embeddings;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The questions the assistant could not answer, for the creators (lot 7, PR 3): those alike gathered (by their
 * meaning, or by their words when it is unknown), each group an idea of tutorial; those still open, and those a
 * tutorial was asked for. Who asked is shown only if the company chose it.
 */
final class UnansweredQuestions
{
    public const ACTIONS = ['request' => 'requested', 'dismiss' => 'dismissed', 'reopen' => null];
    /**
     * Two questions this close in meaning are said again in other words (cosine of text-embedding-3-small). Measured
     * on 18/11: « je pose un congé » / « des jours de congé payé » 0.77; but « exporter la paie » / « imprimer la
     * fiche de paie » 0.68, two needs, and « congé » / « vacances » 0.58, one need, below « congé » / « maladie »
     * 0.60. No threshold tells them apart: only the questions said again are gathered, a group never hides another.
     */
    private const ALIKE = 0.75;
    private const DAYS = 180;
    private const MAX = 1000;
    private const PHRASINGS = 4;

    public function __construct(private Connection $db)
    {
    }

    /**
     * @return array{open: list<array<string,mixed>>, requested: list<array<string,mixed>>}
     */
    public function of(WorkspaceEntity $workspace): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT q.id, q.user_id, q.question, q.embedding, q.handled, q.created_at, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS name"
                . " FROM learner_question q JOIN user u ON u.id = q.user_id WHERE q.workspace_id = ? AND q.status = 'unanswered'"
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
     * The questions gathered, the latest first: each joins the first group whose question means the same, or whose
     * words are the same when the meaning is unknown.
     *
     * ponytail: each question is compared to each group, a few hundred at most; a clustering by the index if a company
     * gets thousands of questions left unanswered.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private static function groups(array $rows, bool $names): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $vector = $row['embedding'] === null ? null : Embeddings::unpack((string) $row['embedding']);
            $words = Words::of((string) $row['question']);
            sort($words);
            $key = implode(' ', array_unique($words));
            $home = null;
            foreach ($groups as $n => $group) {
                if ($vector !== null && $group['vector'] !== null ? self::cosine($vector, $group['vector']) >= self::ALIKE : $key === $group['key']) {
                    $home = $n;
                    break;
                }
            }
            if ($home === null) {
                $groups[] = ['vector' => $vector, 'key' => $key, 'rows' => []];
                $home = array_key_last($groups);
            }
            $groups[$home]['rows'][] = $row;
        }

        return array_map(static function (array $group) use ($names): array {
            $rows = $group['rows'];
            $first = $rows[0];
            $phrasings = array_values(array_unique(array_map(static fn(array $r): string => (string) $r['question'], $rows)));

            return [
                'id' => Uuid::fromBytes($first['id'])->toString(),
                'question' => (string) $first['question'],
                'phrasings' => array_slice($phrasings, 1, self::PHRASINGS),
                'count' => count($rows),
                'people' => count(array_unique(array_column($rows, 'user_id'))),
                'names' => $names ? array_values(array_unique(array_column($rows, 'name'))) : null,
                'last_at' => strtotime((string) $first['created_at']),
                'ids' => array_map(static fn(array $r): string => Uuid::fromBytes($r['id'])->toString(), $rows),
            ];
        }, $groups);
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
