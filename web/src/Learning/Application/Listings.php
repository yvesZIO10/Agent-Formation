<?php

declare(strict_types=1);

namespace Learning\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseEntity;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Notifications\Notifications;
use User\Domain\Entities\UserEntity;

/**
 * The sale of a course on the common market place (lot 6, palier 6, PR 1). Who builds the courses prepares its
 * sheet: the price in CFA francs, the text of the shop window, the lessons open to all, the category of the
 * market, and whether the buyers reach the forum and the announcements. The owner or an admin submits it; the
 * super-admin puts it online or refuses it, with a reason, and may withdraw it. A course online stays alive:
 * what changes in it reaches its buyers, and a new price is not checked again.
 */
class Listings
{
    public const DRAFT = 'draft';
    public const SUBMITTED = 'submitted';
    public const LIVE = 'live';
    public const REJECTED = 'rejected';
    public const WITHDRAWN = 'withdrawn';

    public const PRICE_MIN = 500;
    public const PRICE_MAX = 5_000_000;
    public const PITCH_MAX = 5000;

    public function __construct(
        private Connection $db,
        private EntityManagerInterface $em,
        private Courses $courses,
        private Notifications $notifications,
    ) {
    }

    /**
     * The sheet of a course, or a blank one, its text taken from the course.
     *
     * @return array<string,mixed>
     */
    public function of(CourseEntity $course): array
    {
        $row = $this->row($course);

        return $row === null ? [
            'id' => null,
            'price' => null,
            'pitch' => $course->getDescription(),
            'category' => null,
            'preview_lessons' => [],
            'community_open' => false,
            'status' => self::DRAFT,
            'reason' => null,
            'submitted_at' => null,
            'decided_at' => null,
        ] : self::view($row);
    }

    /**
     * Prepared or changed; its state stays: a price changed online stays online.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function save(CourseEntity $course, array $input): array
    {
        $current = $this->of($course);
        $price = array_key_exists('price', $input) ? $input['price'] : $current['price'];
        if ($price !== null && (!is_int($price) || $price < self::PRICE_MIN || $price > self::PRICE_MAX)) {
            throw new InvalidArgumentException('Give a price from ' . self::PRICE_MIN . ' to ' . self::PRICE_MAX . ' CFA francs.');
        }
        $pitch = array_key_exists('pitch', $input) ? $input['pitch'] : $current['pitch'];
        if ($pitch !== null && (!is_string($pitch) || mb_strlen($pitch) > self::PITCH_MAX)) {
            throw new InvalidArgumentException('Write the text of the shop window in ' . self::PITCH_MAX . ' characters at most.');
        }
        $pitch = $pitch === null || trim($pitch) === '' ? null : trim($pitch);
        $category = array_key_exists('category', $input) ? $input['category'] : $current['category']['id'] ?? null;
        if ($category !== null && (!is_string($category) || !Uuid::isValid($category) || $this->db->fetchOne('SELECT 1 FROM market_category WHERE id = ?', [Uuid::fromString($category)->getBytes()], [ParameterType::BINARY]) === false)) {
            throw new InvalidArgumentException('This category of the market place does not exist.');
        }
        $previews = array_key_exists('preview_lessons', $input) ? $input['preview_lessons'] : $current['preview_lessons'];
        $lessons = $this->lessonIds($course);
        if (!is_array($previews) || array_diff($previews, $lessons) !== []) {
            throw new InvalidArgumentException('A lesson open to all must be a lesson of this course.');
        }
        if ($lessons !== [] && count(array_unique($previews)) >= count($lessons)) {
            throw new InvalidArgumentException('Keep at least one lesson for the buyers.');
        }
        $open = array_key_exists('community_open', $input) ? $input['community_open'] : $current['community_open'];
        if (!is_bool($open)) {
            throw new InvalidArgumentException('Say whether the buyers reach the forum and the announcements.');
        }

        $values = [
            'price' => $price,
            'pitch' => $pitch,
            'market_category_id' => $category === null ? null : Uuid::fromString($category)->getBytes(),
            'preview_lessons' => json_encode(array_values(array_unique($previews))),
            'community_open' => $open ? 1 : 0,
            'updated_at' => time(),
        ];
        $types = ['market_category_id' => ParameterType::BINARY];
        if ($current['id'] === null) {
            $this->db->insert('listing', $values + [
                'id' => Uuid::uuid7()->getBytes(),
                'workspace_id' => $course->getWorkspace()->getId()->getValue()->getBytes(),
                'course_id' => $course->getId()->getValue()->getBytes(),
                'status' => self::DRAFT,
                'created_at' => time(),
            ], $types + ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'course_id' => ParameterType::BINARY]);
        } else {
            $this->db->update('listing', $values, ['id' => Uuid::fromString($current['id'])->getBytes()], $types + ['id' => ParameterType::BINARY]);
        }

        return $this->of($course);
    }

    /**
     * Sent to the super-admin: the course published, a price and a category given.
     *
     * @return array<string,mixed>
     */
    public function submit(CourseEntity $course): array
    {
        $current = $this->of($course);
        if ($course->getStatus() !== CourseEntity::PUBLISHED) {
            throw new InvalidArgumentException('Publish the course before putting it on sale.');
        }
        if ($current['price'] === null || $current['category'] === null || $current['pitch'] === null) {
            throw new InvalidArgumentException('Give a price, a category and the text of the shop window.');
        }
        if (in_array($current['status'], [self::SUBMITTED, self::LIVE], true)) {
            return $current;
        }
        $this->db->update('listing', ['status' => self::SUBMITTED, 'reason' => null, 'submitted_at' => time()], ['id' => Uuid::fromString((string) $current['id'])->getBytes()], ['id' => ParameterType::BINARY]);

        return $this->of($course);
    }

    /**
     * Taken off the sale by the company, or its submission taken back: a draft again.
     *
     * @return array<string,mixed>
     */
    public function takeBack(CourseEntity $course): array
    {
        $current = $this->of($course);
        if ($current['id'] !== null) {
            $this->db->update('listing', ['status' => self::DRAFT, 'submitted_at' => null], ['id' => Uuid::fromString($current['id'])->getBytes()], ['id' => ParameterType::BINARY]);
        }

        return $this->of($course);
    }

    /**
     * For the super-admin: those to check, the oldest first, and those online.
     *
     * @return array{submitted: list<array<string,mixed>>, live: list<array<string,mixed>>}
     */
    public function queue(): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT l.*, c.name AS category_name FROM listing l LEFT JOIN market_category c ON c.id = l.market_category_id
             WHERE l.status IN ('submitted', 'live') ORDER BY l.submitted_at ASC, l.id ASC",
        );
        $views = array_map(fn(array $row): array => $this->forAdmin($row), $rows);

        return [
            'submitted' => array_values(array_filter($views, static fn(array $v): bool => $v['status'] === self::SUBMITTED)),
            'live' => array_values(array_filter($views, static fn(array $v): bool => $v['status'] === self::LIVE)),
        ];
    }

    /**
     * Put online, refused or withdrawn by the super-admin, with a reason but to put it online; the company is told.
     */
    public function decide(string $id, string $decision, mixed $reason, UserEntity $by): void
    {
        $row = Uuid::isValid($id) ? $this->db->fetchAssociative('SELECT * FROM listing WHERE id = ?', [Uuid::fromString($id)->getBytes()], [ParameterType::BINARY]) : false;
        $allowed = ['approve' => [self::SUBMITTED], 'reject' => [self::SUBMITTED], 'withdraw' => [self::LIVE]];
        if ($row === false || !isset($allowed[$decision])) {
            throw new InvalidArgumentException('This sheet of sale does not exist.');
        }
        if (!in_array($row['status'], $allowed[$decision], true)) {
            throw new InvalidArgumentException('This sheet is not waiting for that decision.');
        }
        $reason = is_string($reason) ? mb_substr(trim($reason), 0, 500) : '';
        if ($decision !== 'approve' && $reason === '') {
            throw new InvalidArgumentException('Say why, for the company.');
        }
        $status = ['approve' => self::LIVE, 'reject' => self::REJECTED, 'withdraw' => self::WITHDRAWN][$decision];
        $this->db->update('listing', [
            'status' => $status,
            'reason' => $reason === '' ? null : $reason,
            'decided_at' => time(),
            'decided_by' => mb_substr(trim($by->getFirstName()->value . ' ' . $by->getLastName()->value), 0, 255),
        ], ['id' => $row['id']], ['id' => ParameterType::BINARY]);

        $course = $this->em->find(CourseEntity::class, new Id(Uuid::fromBytes($row['course_id'])->toString()));
        if ($course instanceof CourseEntity) {
            foreach (Questions::team($this->db, $course) as $person) {
                $this->notifications->notify(Uuid::fromBytes($person)->toString(), (string) $course->getWorkspace()->getId(), "listing_{$status}", $course->getTitle(), "/app/courses/{$course->getId()}?tab=sale", $reason === '' ? null : $reason);
            }
        }
    }

    /**
     * The categories of the market place, the parents first, each followed by its children.
     *
     * @return list<array<string,mixed>>
     */
    public function categories(): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT id, parent_id, name, position FROM market_category ORDER BY position ASC, name ASC');
        $out = [];
        foreach ($rows as $row) {
            if ($row['parent_id'] !== null) {
                continue;
            }
            $out[] = ['id' => Uuid::fromBytes($row['id'])->toString(), 'parent_id' => null, 'name' => $row['name']];
            foreach ($rows as $child) {
                if ($child['parent_id'] === $row['id']) {
                    $out[] = ['id' => Uuid::fromBytes($child['id'])->toString(), 'parent_id' => Uuid::fromBytes($row['id'])->toString(), 'name' => $child['name']];
                }
            }
        }

        return $out;
    }

    /** A category added, under another if given: two levels, as the categories of the companies. */
    public function addCategory(mixed $name, mixed $parent): void
    {
        $name = is_string($name) ? trim((string) preg_replace('/\s+/u', ' ', $name)) : '';
        if ($name === '' || mb_strlen($name) > 80) {
            throw new InvalidArgumentException('Give the category a name, 80 characters at most.');
        }
        $parentBytes = null;
        if ($parent !== null) {
            $row = is_string($parent) && Uuid::isValid($parent) ? $this->db->fetchAssociative('SELECT id, parent_id FROM market_category WHERE id = ?', [Uuid::fromString($parent)->getBytes()], [ParameterType::BINARY]) : false;
            if ($row === false || $row['parent_id'] !== null) {
                throw new InvalidArgumentException('A category goes under a main category only.');
            }
            $parentBytes = $row['id'];
        }
        $this->db->insert('market_category', [
            'id' => Uuid::uuid7()->getBytes(),
            'parent_id' => $parentBytes,
            'name' => $name,
            'position' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM market_category'),
            'created_at' => time(),
        ], ['id' => ParameterType::BINARY, 'parent_id' => ParameterType::BINARY]);
    }

    public function renameCategory(string $id, mixed $name): void
    {
        $name = is_string($name) ? trim((string) preg_replace('/\s+/u', ' ', $name)) : '';
        if ($name === '' || mb_strlen($name) > 80 || !Uuid::isValid($id)) {
            throw new InvalidArgumentException('Give the category a name, 80 characters at most.');
        }
        $this->db->update('market_category', ['name' => $name], ['id' => Uuid::fromString($id)->getBytes()], ['id' => ParameterType::BINARY]);
    }

    /** Removed with its children; the courses it held keep their sheet, without a category. */
    public function removeCategory(string $id): void
    {
        if (Uuid::isValid($id)) {
            $this->db->delete('market_category', ['id' => Uuid::fromString($id)->getBytes()], ['id' => ParameterType::BINARY]);
        }
    }

    /** @return array<string,mixed>|null */
    private function row(CourseEntity $course): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT l.*, c.name AS category_name FROM listing l LEFT JOIN market_category c ON c.id = l.market_category_id WHERE l.course_id = ?',
            [$course->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );

        return $row === false ? null : $row;
    }

    /** @return list<string> */
    private function lessonIds(CourseEntity $course): array
    {
        return array_map(
            static fn(string $bytes): string => Uuid::fromBytes($bytes)->toString(),
            $this->db->fetchFirstColumn(
                'SELECT l.id FROM lesson l JOIN course_section s ON s.id = l.course_section_id WHERE s.course_id = ?',
                [$course->getId()->getValue()->getBytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    /**
     * The sheet, the course it sells and the company, as the super-admin checks them.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function forAdmin(array $row): array
    {
        $view = self::view($row);
        $course = $this->em->find(CourseEntity::class, new Id(Uuid::fromBytes($row['course_id'])->toString()));
        if (!$course instanceof CourseEntity) {
            return $view;
        }
        $full = $this->courses->view($course);

        return $view + [
            'course' => [
                'id' => (string) $course->getId(),
                'title' => $course->getTitle(),
                'subtitle' => $full['subtitle'],
                'status' => $course->getStatus(),
                'sections' => array_map(static fn(array $s): array => [
                    'title' => $s['title'],
                    'lessons' => array_map(static fn(array $l): array => ['id' => $l['id'], 'title' => $l['title'], 'type' => $l['type'], 'duration_ms' => $l['duration_ms'] ?? null], $s['lessons']),
                ], $full['sections']),
            ],
            'company' => $course->getWorkspace()->getName()->value,
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function view(array $row): array
    {
        $previews = json_decode((string) $row['preview_lessons'], true);

        return [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'price' => $row['price'] === null ? null : (int) $row['price'],
            'pitch' => $row['pitch'],
            'category' => $row['market_category_id'] === null ? null : ['id' => Uuid::fromBytes($row['market_category_id'])->toString(), 'name' => $row['category_name']],
            'preview_lessons' => is_array($previews) ? $previews : [],
            'community_open' => (bool) $row['community_open'],
            'status' => $row['status'],
            'reason' => $row['reason'],
            'submitted_at' => $row['submitted_at'] === null ? null : (int) $row['submitted_at'],
            'decided_at' => $row['decided_at'] === null ? null : (int) $row['decided_at'],
        ];
    }
}
