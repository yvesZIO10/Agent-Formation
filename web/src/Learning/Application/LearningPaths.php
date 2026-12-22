<?php

declare(strict_types=1);

namespace Learning\Application;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LearningPathEntity;
use Learning\Domain\Entities\LearningPathItemEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The learning paths of a company (lot 6, palier 4): built by who builds the
 * courses, followed by every member once published. A path holds courses of
 * its company only; what a person sees of it, and where they are, comes from
 * the catalogue: a course they may not read is not shown in it.
 */
class LearningPaths
{
    public function __construct(
        private EntityManagerInterface $em,
        private Courses $courses,
        private Catalogue $catalogue,
        private PathEnrollments $enrollments,
    ) {
    }

    /**
     * Every path of the company, the latest changed first.
     *
     * @return list<array<string,mixed>>
     */
    public function all(): array
    {
        $summaries = $this->summaries();

        return array_map(
            fn(LearningPathEntity $path): array => $this->summary($path, $summaries),
            $this->em->getRepository(LearningPathEntity::class)->findBy([], ['updatedAt' => 'DESC', 'id.value' => 'DESC']),
        );
    }

    public function find(mixed $id, WorkspaceEntity $workspace): ?LearningPathEntity
    {
        return $this->courses->find(LearningPathEntity::class, $id, $workspace);
    }

    /** @return array<string,mixed> */
    public function create(WorkspaceEntity $workspace, UserEntity $by, string $title): array
    {
        $path = new LearningPathEntity($workspace, $by, $title);
        $this->em->persist($path);
        $this->em->flush();

        return $this->view($path);
    }

    /**
     * Its title, description, order and state. Published, every course of it is published.
     *
     * @param array<string,mixed> $changes title, description, ordered, status
     * @return array<string,mixed>
     */
    public function edit(LearningPathEntity $path, array $changes): array
    {
        $this->em->getConnection()->transactional(function () use ($path, $changes): void {
            $this->em->refresh($path, LockMode::PESSIMISTIC_WRITE);
            $this->applyChanges($path, $changes);
        });

        return $this->view($path);
    }

    /** @param array<string,mixed> $changes */
    private function applyChanges(LearningPathEntity $path, array $changes): void
    {
        $before = [$path->getTitle(), $path->getDescription(), $path->isOrdered()];
        $wasPublished = $path->getStatus() === LearningPathEntity::PUBLISHED;
        $hadEdition = $path->getPublishedAt() !== null;
        if (array_key_exists('title', $changes)) {
            $path->entitle(is_string($changes['title']) ? $changes['title'] : '');
        }
        if (array_key_exists('description', $changes)) {
            $path->describe(is_string($changes['description']) || $changes['description'] === null
                ? $changes['description']
                : throw new InvalidArgumentException('description is a text.'));
        }
        if (array_key_exists('ordered', $changes)) {
            $path->order(is_bool($changes['ordered']) ? $changes['ordered'] : throw new InvalidArgumentException('ordered is true or false.'));
        }
        $status = $changes['status'] ?? null;
        if ($status !== null) {
            if (!in_array($status, LearningPathEntity::STATUSES, true)) {
                throw new InvalidArgumentException('The state is draft, published or archived.');
            }
            if ($status === LearningPathEntity::PUBLISHED) {
                $courses = $this->coursesOf($path);
                if ($courses === []) {
                    throw new InvalidArgumentException('A path is published with one course at least.');
                }
                foreach ($courses as $course) {
                    if ($course->getStatus() !== CourseEntity::PUBLISHED) {
                        throw new InvalidArgumentException('A course of the path is not published: publish it, or take it out of the path.');
                    }
                }
                $path->publish();
            } else {
                $path->withdraw($status === LearningPathEntity::ARCHIVED);
            }
        }
        if (
            $path->getStatus() === LearningPathEntity::PUBLISHED && $hadEdition
            && (!$wasPublished || $before !== [$path->getTitle(), $path->getDescription(), $path->isOrdered()])
        ) {
            $path->nextRevision();
        }
        $this->em->flush();
        if (!$wasPublished && $path->getStatus() === LearningPathEntity::PUBLISHED) {
            $this->enrollments->recognisePriorStudy($path);
        }
    }

    /** @param array<mixed> $ids */
    public function publicationIssue(WorkspaceEntity $workspace, array $ids): ?string
    {
        if ($ids === [] || count($ids) > LearningPathEntity::COURSES_MAX) {
            return 'Choisissez entre 1 et ' . LearningPathEntity::COURSES_MAX . ' formations.';
        }
        $seen = [];
        foreach ($ids as $id) {
            $course = is_string($id) ? $this->courses->find(CourseEntity::class, $id, $workspace) : null;
            if (!$course) {
                return 'Une formation du parcours est introuvable.';
            }
            if (isset($seen[(string) $course->getId()])) {
                return 'Une formation ne peut apparaître deux fois dans le parcours.';
            }
            $seen[(string) $course->getId()] = true;
            if ($course->getStatus() !== CourseEntity::PUBLISHED) {
                return 'Publiez d’abord la formation « ' . $course->getTitle() . ' » ou retirez-la du parcours.';
            }
        }

        return null;
    }

    /**
     * Its courses, in this order: the list given is the whole path. Each is a course of the company,
     * once; a published path takes published courses only.
     *
     * @param array<mixed> $courseIds
     * @return array<string,mixed>
     */
    public function arrange(LearningPathEntity $path, array $courseIds): array
    {
        $ids = array_values($courseIds);
        if (count($ids) > LearningPathEntity::COURSES_MAX) {
            throw new InvalidArgumentException('A path holds ' . LearningPathEntity::COURSES_MAX . ' courses at most.');
        }
        if (count(array_unique(array_map('strval', $ids))) !== count($ids)) {
            throw new InvalidArgumentException('A course is in a path once.');
        }
        $courses = [];
        foreach ($ids as $id) {
            $course = $this->courses->find(CourseEntity::class, $id, $path->getWorkspace())
                ?? throw new InvalidArgumentException('A course of the path does not exist.');
            if ($course->getStatus() === CourseEntity::ARCHIVED) {
                throw new InvalidArgumentException('An archived course does not go in a path.');
            }
            if ($path->getStatus() === LearningPathEntity::PUBLISHED && $course->getStatus() !== CourseEntity::PUBLISHED) {
                throw new InvalidArgumentException('A published path takes published courses only.');
            }
            $courses[] = $course;
        }
        if ($path->getStatus() === LearningPathEntity::PUBLISHED && $courses === []) {
            throw new InvalidArgumentException('A published path keeps one course at least.');
        }
        $this->em->getConnection()->transactional(function () use ($path, $courses): void {
            $this->em->refresh($path, LockMode::PESSIMISTIC_WRITE);
            $items = $this->items($path);
            if (array_map(static fn(LearningPathItemEntity $item) => $item->getCourse(), $items) === $courses) {
                return;
            }
            if ($path->getStatus() === LearningPathEntity::PUBLISHED) {
                if (!$courses || array_filter($courses, static fn(CourseEntity $c): bool => $c->getStatus() !== CourseEntity::PUBLISHED)) {
                    throw new InvalidArgumentException('A published path needs published courses.');
                }
                $path->nextRevision();
            }
            foreach ($items as $item) {
                $this->em->remove($item);
            }
            $this->em->flush();
            foreach ($courses as $rank => $course) {
                $this->em->persist(new LearningPathItemEntity($path, $course, $rank));
            }
            $path->touch();
            $this->em->flush();
            if ($path->getStatus() === LearningPathEntity::PUBLISHED) {
                $this->enrollments->recognisePriorStudy($path);
            }
        });

        return $this->view($path);
    }

    /** A path is deleted unpublished: what was learnt on its courses stays, on the courses. */
    public function remove(LearningPathEntity $path): void
    {
        if ($path->getStatus() === LearningPathEntity::PUBLISHED) {
            throw new InvalidArgumentException('A published path is withdrawn before it is deleted.');
        }
        $this->em->remove($path);
        $this->em->flush();
    }

    /**
     * The path for who builds it: its courses as the builder lists them.
     *
     * @return array<string,mixed>
     */
    public function view(LearningPathEntity $path): array
    {
        $summaries = $this->summaries();

        return $this->summary($path, $summaries) + [
            'courses' => array_values(array_filter(array_map(
                static fn(CourseEntity $c): ?array => $summaries[(string) $c->getId()] ?? null,
                $this->coursesOf($path),
            ))),
        ];
    }

    /**
     * The published paths a person may follow, with how far they are.
     *
     * @return list<array<string,mixed>>
     */
    public function published(UserEntity $user): array
    {
        $mine = $this->mine($user);

        $editions = $this->enrollments->forLearner($user);

        return array_values(array_map(
            fn(LearningPathEntity $path): array => $this->learnerView($path, $mine, false, $editions[(string) $path->getId()] ?? null),
            $this->em->getRepository(LearningPathEntity::class)->findBy(['status' => LearningPathEntity::PUBLISHED], ['publishedAt' => 'DESC', 'id.value' => 'DESC']),
        ));
    }

    /** A path a person may follow: published, of the company. */
    public function followable(mixed $id, WorkspaceEntity $workspace): ?LearningPathEntity
    {
        $path = $this->find($id, $workspace);

        return $path?->getStatus() === LearningPathEntity::PUBLISHED ? $path : null;
    }

    /**
     * The path as a person follows it: its courses they may read, where they are in each, the
     * courses still closed when the order is imposed, and whether all are finished.
     *
     * @return array<string,mixed>
     */
    public function follow(LearningPathEntity $path, UserEntity $user): array
    {
        $edition = $this->enrollments->forLearner($user, $path->getWorkspace())[(string) $path->getId()] ?? null;

        return $this->learnerView($path, $this->mine($user), true, $edition);
    }

    /**
     * @param array<string,array<string,mixed>> $mine the catalogue of the person, by course
     * @return array<string,mixed>
     */
    private function learnerView(LearningPathEntity $path, array $mine, bool $withCourses, ?array $edition): array
    {
        $courses = [];
        $requirements = $edition['courses'] ?? null;
        if ($requirements !== null) {
            foreach ($requirements as $rank => $required) {
                if (isset($mine[$required['id']])) {
                    // Only safe metadata is frozen. Keep fresh media URLs, current access and ratings.
                    $courses[] = ['position' => $rank + 1] + $required + $mine[$required['id']];
                }
            }
        } else {
            foreach ($this->coursesOf($path) as $course) {
                if (isset($mine[(string) $course->getId()])) {
                    $courses[] = $mine[(string) $course->getId()];
                }
            }
        }

        $program = $requirements ?? $courses;
        $done = count(array_filter($program, static fn(array $c): bool => (bool) $c['completed']));
        $completed = $program !== [] && $done === count($program);
        $view = [
            'id' => (string) $path->getId(),
            'title' => $edition['title'] ?? $path->getTitle(),
            'description' => $edition === null ? $path->getDescription() : $edition['description'],
            'ordered' => $edition['ordered'] ?? $path->isOrdered(),
            'version_number' => $edition['version_number'] ?? $path->getRevision(),
            'pinned' => $edition !== null,
            'unavailable_count' => count($program) - count($courses),
            'courses_count' => count($program),
            'courses_done' => $done,
            'duration_ms' => array_sum(array_column($program, 'duration_ms')),
            'poster_url' => $courses[0]['poster_url'] ?? null,
            'started' => $edition !== null || array_filter($courses, static fn(array $c): bool => (bool) $c['enrolled']) !== [],
            'completed' => $completed,
            'completed_at' => $completed && $edition !== null ? max(array_column($program, 'completed_at')) : null,
            'course_ids' => array_column($courses, 'id'),
        ];

        return $withCourses ? $view + ['courses' => $courses] : $view;
    }

    /** @return array<string,array<string,mixed>> */
    private function mine(UserEntity $user): array
    {
        return array_column($this->catalogue->all($user), null, 'id');
    }

    /**
     * @param array<string,array<string,mixed>> $summaries
     * @return array<string,mixed>
     */
    private function summary(LearningPathEntity $path, array $summaries): array
    {
        $courses = array_values(array_filter(array_map(
            static fn(CourseEntity $c): ?array => $summaries[(string) $c->getId()] ?? null,
            $this->coursesOf($path),
        )));

        return [
            'id' => (string) $path->getId(),
            'title' => $path->getTitle(),
            'description' => $path->getDescription(),
            'ordered' => $path->isOrdered(),
            'version_number' => $path->getRevision(),
            'status' => $path->getStatus(),
            'courses_count' => count($courses),
            'duration_ms' => array_sum(array_map(static fn(array $c): int => (int) $c['duration_ms'], $courses)),
            'poster_url' => $courses[0]['poster_url'] ?? null,
            'published_at' => $path->getPublishedAt()?->getTimestamp(),
            'updated_at' => $path->getUpdatedAt()->getTimestamp(),
        ];
    }

    /** @return array<string,array<string,mixed>> */
    private function summaries(): array
    {
        return array_column($this->courses->all(), null, 'id');
    }

    /** @return list<LearningPathItemEntity> */
    private function items(LearningPathEntity $path): array
    {
        return $this->em->getRepository(LearningPathItemEntity::class)->findBy(['path' => $path], ['position' => 'ASC', 'id.value' => 'ASC']);
    }

    /** @return list<CourseEntity> its courses, in their order */
    public function coursesOf(LearningPathEntity $path): array
    {
        return array_map(static fn(LearningPathItemEntity $item): CourseEntity => $item->getCourse(), $this->items($path));
    }
}
