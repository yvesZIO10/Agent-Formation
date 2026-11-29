<?php

declare(strict_types=1);

namespace Learning\Application;

use Agent\Domain\Entities\MediaAssetEntity;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\CourseFileEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\LessonResourceEntity;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The public shop window of the market place (lot 6, palier 6, PR 2), read with no sign-in: the courses on sale
 * (a sheet put online by the super-admin, its course published), searched and by category, and the page of one.
 * Of its lessons, those open to all are read whole; the others show their title only. A quiz is never open: it is
 * taken once bought. Each company is entered for its own course only, as the cron does, company by company.
 */
class Market
{
    /** ponytail: one page of cards, each course read whole; a paging cursor once the shop holds more. */
    private const CARDS_MAX = 60;

    /** The sheets online whose course is published, with their category and company name. */
    private const LIVE = "SELECT l.*, m.name AS category_name, mp.name AS parent_category_name, w.name AS company_name FROM listing l
        JOIN course c ON c.id = l.course_id AND c.status = 'published'
        JOIN workspace w ON w.id = l.workspace_id
        LEFT JOIN market_category m ON m.id = l.market_category_id
        LEFT JOIN market_category mp ON mp.id = m.parent_id
        WHERE l.status = 'live'";

    public function __construct(
        private Connection $db,
        private EntityManagerInterface $em,
        private WorkspaceScope $scope,
        private Courses $courses,
        private Listings $listings,
        private Reviews $reviews,
        private PurchaseAccess $purchases,
        private Coupons $coupons,
    ) {
    }

    /**
     * The categories, and the courses on sale, the newest online first: searched in the title, the subtitle and
     * the text of the shop window; in a category, its sub-categories with it.
     *
     * @return array{categories: list<array<string,mixed>>, courses: list<array<string,mixed>>}
     */
    public function home(string $search, ?string $category): array
    {
        $where = '';
        $params = [];
        $types = [];
        $search = mb_substr(trim($search), 0, 100);
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where .= ' AND (c.title LIKE ? OR c.subtitle LIKE ? OR l.pitch LIKE ? OR w.name LIKE ? OR m.name LIKE ? OR mp.name LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like, $like);
            array_push($types, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING);
        }
        if ($category !== null && Uuid::isValid($category)) {
            $where .= ' AND (m.id = ? OR m.parent_id = ?)';
            $bytes = Uuid::fromString($category)->getBytes();
            array_push($params, $bytes, $bytes);
            array_push($types, ParameterType::BINARY, ParameterType::BINARY);
        }
        $rows = $this->db->fetchAllAssociative(
            self::LIVE . $where . ' ORDER BY l.decided_at DESC, l.id DESC LIMIT ' . self::CARDS_MAX,
            $params,
            $types,
        );

        return [
            'categories' => $this->listings->categories(),
            'courses' => array_values(array_filter(array_map(fn(array $row): ?array => $this->inside($row, fn(CourseEntity $course): array => $this->card($course, $row, $this->courses->view($course))), $rows))),
        ];
    }

    /**
     * The page of a course on sale, read through sold(); for who is signed in, whether they bought it.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public function page(CourseEntity $course, array $row, ?UserEntity $viewer = null): array
    {
        $open = self::open($row);
        $view = $this->courses->view($course);
        foreach ($view['sections'] as &$section) {
            foreach ($section['lessons'] as &$lesson) {
                unset($lesson['request_id']);
                if (!isset($open[$lesson['id']]) || $lesson['type'] === LessonEntity::QUIZ) {
                    $lesson = array_intersect_key($lesson, array_flip(['id', 'type', 'title', 'duration_ms'])) + ['locked' => true];
                }
            }
            unset($lesson);
        }
        unset($section);
        $workspace = $course->getWorkspace();
        $id = Uuid::fromBytes($row['id'])->toString();
        $card = $this->card($course, $row, $view);

        return array_merge($view, $card, [
            'on_sale' => true,
            'pitch' => $row['pitch'],
            'category' => $row['category_name'] === null ? null : [
                'id' => Uuid::fromBytes($row['market_category_id'])->toString(),
                'name' => $row['category_name'],
                'parent_name' => $row['parent_category_name'] ?? null,
            ],
            'company' => [
                'name' => $workspace->getName()->value,
                'logo_url' => $workspace->getLogoKey() === null ? null : "/api/market/courses/{$id}/logo",
            ],
            'workspace_id' => (string) $workspace->getId(),
            'course_id' => (string) $course->getId(),
            'bought' => $viewer !== null && $this->purchases->bought($viewer, $workspace, (string) $course->getId()),
            'own_company' => $viewer !== null && $this->purchases->isMember($viewer, $workspace),
        ]);
    }

    /**
     * The cards of these sheets, in their order, those still on sale only: what a basket shows (PR 4); with a
     * coupon, the price it lowers to and the price it was taken from (PR 6).
     *
     * @param mixed $ids the sheets of sale, by id
     * @return list<array<string,mixed>>
     * @throws \InvalidArgumentException when a coupon is given and fits none of them
     */
    public function cards(mixed $ids, mixed $coupon = null): array
    {
        $ids = is_array($ids) ? array_slice(array_values(array_unique(array_filter($ids, static fn(mixed $id): bool => is_string($id) && Uuid::isValid($id)))), 0, Basket::MAX) : [];
        if ($ids === []) {
            return [];
        }
        $found = $this->db->fetchAllAssociative(
            self::LIVE . ' AND l.id IN (?)',
            [array_map(static fn(string $id): string => Uuid::fromString($id)->getBytes(), $ids)],
            [ArrayParameterType::BINARY],
        );
        $rows = [];
        foreach ($found as $row) {
            $rows[Uuid::fromBytes($row['id'])->toString()] = $row;
        }
        $cards = [];
        foreach ($ids as $id) {
            $card = isset($rows[$id]) ? $this->inside($rows[$id], fn(CourseEntity $course): array => $this->card($course, $rows[$id], $this->courses->view($course))) : null;
            if ($card !== null) {
                $cards[] = $card;
            }
        }
        $priced = $this->coupons->apply(array_column($cards, 'price', 'id'), $coupon);

        return array_map(static fn(array $card): array => array_merge($card, $priced[$card['id']]), $cards);
    }

    /**
     * Inside the company that sells this course, a reading of it, or null when it is not on sale.
     *
     * @template T
     * @param callable(CourseEntity, array<string,mixed>): T $read
     * @return T|null
     */
    public function sold(string $id, callable $read): mixed
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $row = $this->db->fetchAssociative(self::LIVE . ' AND l.id = ?', [Uuid::fromString($id)->getBytes()], [ParameterType::BINARY]);

        return $row === false ? null : $this->inside($row, $read);
    }

    /**
     * A video of a lesson open to all of this course; nothing else of the company.
     *
     * @param array<string,mixed> $row
     */
    public function video(CourseEntity $course, array $row, string $id): ?MediaAssetEntity
    {
        $asset = Uuid::isValid($id) ? $this->em->find(MediaAssetEntity::class, new Id($id)) : null;
        if (!$asset instanceof MediaAssetEntity || $asset->getStatus() !== MediaAssetEntity::READY) {
            return null;
        }
        foreach ($this->openLessons($course, $row) as $lesson) {
            if ($lesson->getVideo() === $asset) {
                return $asset;
            }
        }

        return null;
    }

    /**
     * A file of a lesson open to all of this course, or one of its resources. The file of the lesson is taken
     * away only when its creator let it go.
     *
     * @param array<string,mixed> $row
     */
    public function file(CourseEntity $course, array $row, string $id, bool $away): ?CourseFileEntity
    {
        $file = Uuid::isValid($id) ? $this->em->find(CourseFileEntity::class, new Id($id)) : null;
        if (!$file instanceof CourseFileEntity || !$file->getWorkspace()->getId()->equals($course->getWorkspace()->getId())) {
            return null;
        }
        foreach ($this->openLessons($course, $row) as $lesson) {
            if ($lesson->getFile() === $file && (!$away || $lesson->isDownloadable())) {
                return $file;
            }
            if ($this->em->getRepository(LessonResourceEntity::class)->findOneBy(['lesson' => $lesson, 'file' => $file]) !== null) {
                return $file;
            }
        }

        return null;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $view
     * @return array<string,mixed>
     */
    private function card(CourseEntity $course, array $row, array $view): array
    {
        $id = Uuid::fromBytes($row['id'])->toString();
        $workspace = $course->getWorkspace();
        $reviews = $this->reviews->of($course, null, buyersOnly: true);

        return [
            'id' => $id,
            'price' => (int) $row['price'],
            'company' => $workspace->getName()->value,
            'company_logo_url' => $workspace->getLogoKey() === null ? null : "/api/market/courses/{$id}/logo",
            'category' => $row['category_name'],
            'category_id' => $row['market_category_id'] === null ? null : Uuid::fromBytes($row['market_category_id'])->toString(),
            'parent_category' => $row['parent_category_name'] ?? null,
            'preview_count' => count($this->openLessons($course, $row)),
            'rating' => $reviews['count'] === 0 ? null : ['average' => $reviews['average'], 'count' => $reviews['count']],
            'decided_at' => isset($row['decided_at']) && $row['decided_at'] !== null ? strtotime((string) $row['decided_at']) : null,
        ] + array_intersect_key($view, array_flip(['title', 'subtitle', 'level', 'lessons_count', 'duration_ms', 'poster_url']));
    }

    /**
     * @template T
     * @param array<string,mixed> $row
     * @param callable(CourseEntity, array<string,mixed>): T $read
     * @return T|null
     */
    private function inside(array $row, callable $read): mixed
    {
        $workspace = $this->scope->global(fn(): ?WorkspaceEntity => $this->em->find(WorkspaceEntity::class, new Id(Uuid::fromBytes($row['workspace_id'])->toString())));
        if (!$workspace instanceof WorkspaceEntity) {
            return null;
        }

        return $this->scope->within($workspace, function () use ($row, $read): mixed {
            $course = $this->em->find(CourseEntity::class, new Id(Uuid::fromBytes($row['course_id'])->toString()));

            return $course instanceof CourseEntity ? $read($course, $row) : null;
        });
    }

    /**
     * The lessons open to all: chosen on the sheet, a quiz never.
     *
     * @param array<string,mixed> $row
     * @return list<LessonEntity>
     */
    private function openLessons(CourseEntity $course, array $row): array
    {
        $open = self::open($row);

        return array_values(array_filter(
            $this->courses->lessons($course),
            static fn(LessonEntity $l): bool => isset($open[(string) $l->getId()]) && $l->getType() !== LessonEntity::QUIZ,
        ));
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,true>
     */
    private static function open(array $row): array
    {
        $ids = json_decode((string) $row['preview_lessons'], true);

        return array_fill_keys(is_array($ids) ? array_filter($ids, 'is_string') : [], true);
    }
}
