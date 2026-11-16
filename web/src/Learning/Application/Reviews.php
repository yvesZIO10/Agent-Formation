<?php

declare(strict_types=1);

namespace Learning\Application;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseEntity;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Notifications\Notifications;
use User\Domain\Entities\UserEntity;

/**
 * The reviews of a course (lot 6, palier 5, PR 2), decided on 15/11: whoever is enrolled and finished at least
 * one lesson gives 1 to 5 stars and, if they wish, a text; one review a person, which they rewrite or remove.
 * Signed with the first name and the initial, between colleagues. Who builds the courses answers once, under it,
 * and its author is told by the bell. A review hidden by the moderation (PR 4) counts no more.
 */
class Reviews
{
    public const BODY_MAX = 2000;

    public function __construct(
        private Connection $db,
        private Notifications $notifications,
    ) {
    }

    /**
     * The average and the count of these courses, for those with a review.
     *
     * @param list<string> $courseIds
     * @return array<string,array{average: float, count: int}>
     */
    public function ratings(array $courseIds): array
    {
        if ($courseIds === []) {
            return [];
        }
        $rows = $this->db->fetchAllAssociative(
            'SELECT course_id, AVG(rating) AS average, COUNT(*) AS n FROM course_review WHERE course_id IN (?) AND hidden_at IS NULL GROUP BY course_id',
            [array_map(static fn(string $id): string => Uuid::fromString($id)->getBytes(), $courseIds)],
            [ArrayParameterType::BINARY],
        );
        $ratings = [];
        foreach ($rows as $row) {
            $ratings[Uuid::fromBytes($row['course_id'])->toString()] = ['average' => round((float) $row['average'], 1), 'count' => (int) $row['n']];
        }

        return $ratings;
    }

    /**
     * What the page of a course shows: the average, how many of each star, the reviews (the person's first),
     * the person's own, and whether they may give one.
     *
     * @return array<string,mixed>
     */
    public function of(CourseEntity $course, ?UserEntity $viewer, bool $buyersOnly = false): array
    {
        $all = $this->list($course, $viewer, $buyersOnly);
        // A review hidden by the moderation is shown to its author alone, and counts no more.
        $reviews = array_values(array_filter($all, static fn(array $r): bool => !$r['hidden']));
        $stars = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
        foreach ($reviews as $review) {
            $stars[$review['rating']]++;
        }
        $count = count($reviews);
        $mine = array_values(array_filter($all, static fn(array $r): bool => $r['mine']))[0] ?? null;

        return [
            'average' => $count === 0 ? null : round(array_sum(array_column($reviews, 'rating')) / $count, 1),
            'count' => $count,
            'stars' => array_map(static fn(int $star, int $n): array => ['star' => $star, 'count' => $n], array_keys($stars), $stars),
            'mine' => $mine,
            'can_review' => $viewer !== null && $this->mayReview($course, $viewer),
            'reviews' => $reviews,
        ];
    }

    /**
     * The reviews of a course, the person's own first, then the latest; on the market place, those of its buyers
     * only (lot 6, palier 6, PR 3).
     *
     * @return list<array<string,mixed>>
     */
    public function list(CourseEntity $course, ?UserEntity $viewer = null, bool $buyersOnly = false): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT r.id, r.user_id, r.rating, r.body, r.reply, r.reply_by, r.replied_at, r.hidden_at, r.created_at, r.updated_at, u.first_name, u.last_name
             FROM course_review r JOIN user u ON u.id = r.user_id
             WHERE r.course_id = ? AND (r.hidden_at IS NULL OR r.user_id = ?)' . ($buyersOnly ? "
               AND EXISTS (SELECT 1 FROM purchase_item i JOIN purchase p ON p.id = i.purchase_id AND p.status = 'paid' WHERE i.course_id = r.course_id AND p.user_id = r.user_id AND " . PurchaseAccess::NOT_REFUNDED . ')' : '') . '
             ORDER BY r.created_at DESC, r.id DESC',
            [self::bytes($course), $viewer?->getId()->getValue()->getBytes() ?? ''],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        $me = $viewer === null ? null : $viewer->getId()->getValue()->getBytes();
        $reviews = array_map(static fn(array $row): array => [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'rating' => (int) $row['rating'],
            'body' => $row['body'],
            'author' => self::signature((string) $row['first_name'], (string) $row['last_name']),
            'mine' => $row['user_id'] === $me,
            'hidden' => $row['hidden_at'] !== null,
            'created_at' => (int) $row['created_at'],
            'updated_at' => (int) $row['updated_at'],
            'reply' => $row['reply'] === null ? null : ['body' => $row['reply'], 'by' => $row['reply_by'], 'at' => (int) $row['replied_at']],
        ], $rows);
        usort($reviews, static fn(array $a, array $b): int => $b['mine'] <=> $a['mine']);

        return $reviews;
    }

    /** Enrolled, and at least one lesson finished. */
    public function mayReview(CourseEntity $course, UserEntity $user): bool
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM lesson_progress p JOIN lesson l ON l.id = p.lesson_id JOIN course_section s ON s.id = l.course_section_id
             JOIN enrollment e ON e.course_id = s.course_id AND e.user_id = p.user_id
             WHERE s.course_id = ? AND p.user_id = ? AND p.completed_at IS NOT NULL',
            [self::bytes($course), $user->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        ) > 0;
    }

    /**
     * Given, or rewritten: one review a person. A reply already given stays, under the new text.
     *
     * @param array<string,mixed> $input
     * @throws ReviewRefused when the person may not review yet
     */
    public function save(CourseEntity $course, UserEntity $user, array $input): void
    {
        if (!$this->mayReview($course, $user)) {
            throw new ReviewRefused();
        }
        $rating = $input['rating'] ?? null;
        if (!is_int($rating) || $rating < 1 || $rating > 5) {
            throw new InvalidArgumentException('Give 1 to 5 stars.');
        }
        $body = self::text($input['body'] ?? null);
        $now = time();
        $values = [self::bytes($course), $user->getId()->getValue()->getBytes()];
        $updated = $this->db->executeStatement(
            'UPDATE course_review SET rating = ?, body = ?, updated_at = ? WHERE course_id = ? AND user_id = ?',
            [$rating, $body, $now, ...$values],
            [ParameterType::INTEGER, ParameterType::STRING, ParameterType::INTEGER, ParameterType::BINARY, ParameterType::BINARY],
        );
        if ($updated > 0) {
            return;
        }
        try {
            $this->db->insert('course_review', [
                'id' => Uuid::uuid7()->getBytes(),
                'workspace_id' => $course->getWorkspace()->getId()->getValue()->getBytes(),
                'course_id' => $values[0],
                'user_id' => $values[1],
                'rating' => $rating,
                'body' => $body,
                'created_at' => $now,
                'updated_at' => $now,
            ], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'course_id' => ParameterType::BINARY, 'user_id' => ParameterType::BINARY]);
        } catch (UniqueConstraintViolationException) {
            // Two saves at once: the first one stands, as if this one came just before it.
        }
    }

    public function remove(CourseEntity $course, UserEntity $user): void
    {
        $this->db->delete(
            'course_review',
            ['course_id' => self::bytes($course), 'user_id' => $user->getId()->getValue()->getBytes()],
            ['course_id' => ParameterType::BINARY, 'user_id' => ParameterType::BINARY],
        );
    }

    /** The answer under a review, given, rewritten or, empty, removed; its author is told when it is new. */
    public function reply(CourseEntity $course, string $id, UserEntity $by, mixed $text): void
    {
        $row = Uuid::isValid($id) ? $this->db->fetchAssociative(
            'SELECT user_id, reply FROM course_review WHERE course_id = ? AND id = ?',
            [self::bytes($course), Uuid::fromString($id)->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        ) : false;
        if ($row === false) {
            throw new InvalidArgumentException('This review does not exist.');
        }
        $body = self::text($text);
        $name = trim($by->getFirstName()->value . ' ' . $by->getLastName()->value);
        $this->db->update(
            'course_review',
            ['reply' => $body, 'reply_by' => $body === null ? null : mb_substr($name, 0, 255), 'replied_at' => $body === null ? null : time()],
            ['id' => Uuid::fromString($id)->getBytes()],
            ['id' => ParameterType::BINARY],
        );
        if ($body !== null && $row['reply'] === null && $row['user_id'] !== $by->getId()->getValue()->getBytes()) {
            $this->notifications->notify(Uuid::fromBytes($row['user_id'])->toString(), (string) $course->getWorkspace()->getId(), 'review_reply', $course->getTitle(), "/app/learn/{$course->getId()}", $name);
        }
    }

    /** « Awa D. »: the first name and the initial, between colleagues. */
    public static function signature(string $first, string $last): string
    {
        $initial = mb_strtoupper(mb_substr(trim($last), 0, 1));

        return trim($first) . ($initial === '' ? '' : " {$initial}.");
    }

    private static function text(mixed $text): ?string
    {
        if ($text !== null && !is_string($text)) {
            throw new InvalidArgumentException('A text is expected.');
        }
        $text = trim((string) $text);
        if (mb_strlen($text) > self::BODY_MAX) {
            throw new InvalidArgumentException('Write ' . self::BODY_MAX . ' characters at most.');
        }

        return $text === '' ? null : $text;
    }

    private static function bytes(CourseEntity $course): string
    {
        return $course->getId()->getValue()->getBytes();
    }
}
