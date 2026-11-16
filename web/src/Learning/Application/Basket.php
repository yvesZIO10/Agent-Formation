<?php

declare(strict_types=1);

namespace Learning\Application;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;

/**
 * The basket of the market place (lot 6, palier 6, PR 4), kept for an account: the courses to buy, paid at once.
 * A visitor's basket lives in their browser and joins their account once signed in: see add(). A course bought
 * already, one of one's own company, or no longer on sale, leaves it.
 */
class Basket
{
    /** As many as one payment takes: see Purchases::start(). */
    public const MAX = 20;

    public function __construct(
        private Connection $db,
        private Market $market,
        private Purchases $purchases,
    ) {
    }

    /**
     * What this person's basket holds, cleared first of what may no longer be bought, and its total.
     *
     * @return array{courses: list<array<string,mixed>>, total: int}
     */
    public function of(UserEntity $user): array
    {
        $me = $user->getId()->getValue()->getBytes();
        $ids = array_map(
            static fn(string $bytes): string => Uuid::fromBytes($bytes)->toString(),
            $this->db->fetchFirstColumn('SELECT listing_id FROM basket_item WHERE user_id = ? ORDER BY created_at ASC, listing_id ASC', [$me], [ParameterType::BINARY]),
        );
        $kept = $this->buyable($user, $ids);
        $gone = array_values(array_diff($ids, $kept));
        if ($gone !== []) {
            $this->db->executeStatement(
                'DELETE FROM basket_item WHERE user_id = ? AND listing_id IN (?)',
                [$me, array_map(static fn(string $id): string => Uuid::fromString($id)->getBytes(), $gone)],
                [ParameterType::BINARY, ArrayParameterType::BINARY],
            );
        }
        $courses = $this->market->cards($kept);

        return ['courses' => $courses, 'total' => array_sum(array_column($courses, 'price'))];
    }

    /**
     * Added, those that may be bought, up to the limit: a course already there stays once.
     *
     * @param mixed $listings the sheets of sale, by id
     * @return array{courses: list<array<string,mixed>>, total: int}
     */
    public function add(UserEntity $user, mixed $listings): array
    {
        $me = $user->getId()->getValue()->getBytes();
        $ids = is_array($listings) ? array_values(array_unique(array_filter($listings, static fn(mixed $id): bool => is_string($id) && Uuid::isValid($id)))) : [];
        $room = self::MAX - (int) $this->db->fetchOne('SELECT COUNT(*) FROM basket_item WHERE user_id = ?', [$me], [ParameterType::BINARY]);
        // In milliseconds, one apart: the basket keeps the order in which they were added.
        $now = (int) (microtime(true) * 1000);
        foreach (array_slice($this->buyable($user, $ids), 0, max(0, $room)) as $n => $id) {
            $this->db->executeStatement(
                'INSERT IGNORE INTO basket_item (user_id, listing_id, created_at) VALUES (?, ?, ?)',
                [$me, Uuid::fromString($id)->getBytes(), $now + $n],
                [ParameterType::BINARY, ParameterType::BINARY, ParameterType::INTEGER],
            );
        }

        return $this->of($user);
    }

    /** @return array{courses: list<array<string,mixed>>, total: int} */
    public function remove(UserEntity $user, string $listing): array
    {
        if (Uuid::isValid($listing)) {
            $this->db->delete('basket_item', ['user_id' => $user->getId()->getValue()->getBytes(), 'listing_id' => Uuid::fromString($listing)->getBytes()], ['user_id' => ParameterType::BINARY, 'listing_id' => ParameterType::BINARY]);
        }

        return $this->of($user);
    }

    /**
     * Of these sheets, in their order, those this person may buy: online, their course published, not bought yet,
     * not of their own company.
     *
     * @param list<string> $ids
     * @return list<string>
     */
    private function buyable(UserEntity $user, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->fetchAllAssociative(
            "SELECT l.id, l.workspace_id, l.course_id FROM listing l JOIN course c ON c.id = l.course_id AND c.status = 'published'
             WHERE l.status = 'live' AND l.id IN (?)",
            [array_map(static fn(string $id): string => Uuid::fromString($id)->getBytes(), $ids)],
            [ArrayParameterType::BINARY],
        );
        $me = $user->getId()->getValue()->getBytes();
        $ok = [];
        foreach ($rows as $row) {
            if (!$this->purchases->owns($me, $row['course_id']) && !$this->purchases->isMember($me, $row['workspace_id'])) {
                $ok[Uuid::fromBytes($row['id'])->toString()] = true;
            }
        }

        return array_values(array_filter($ids, static fn(string $id): bool => isset($ok[$id])));
    }
}
