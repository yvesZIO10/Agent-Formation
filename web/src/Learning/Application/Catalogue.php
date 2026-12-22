<?php

declare(strict_types=1);

namespace Learning\Application;

use Agent\Domain\Entities\MediaAssetEntity;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\CourseFileEntity;
use Learning\Domain\Entities\CourseSectionEntity;
use Learning\Domain\Entities\EnrollmentEntity;
use Learning\Domain\Entities\LearningPathEntity;
use Learning\Domain\Entities\LearningPathItemEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\LessonProgressEntity;
use Learning\Domain\Entities\LessonResourceEntity;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The side of the person who learns (lot 6, palier 2). A course is read when
 * it is published, or archived and begun; a draft never. What its lessons
 * show is read under the same rule, and nothing else of the company.
 */
class Catalogue
{
    /** The share of a video, a tutorial or an audio to reach for it to be finished. */
    public const DONE_AT = 0.9;

    public function __construct(
        private EntityManagerInterface $em,
        private Courses $courses,
        private QuizAttempts $attempts,
        private Reviews $reviews,
        private XapiConnector $xapi,
        private Webinars $webinars,
        private PathEnrollments $pathEnrollments,
        private ?Simulations $simulations = null,
        private ?CourseVersions $courseVersions = null,
        private ?RoleplayAttempts $roleplayAttempts = null,
    ) {
    }

    /**
     * The published courses of the company, and the archived ones this person began; a course
     * still waiting in an ordered path tells which course it waits for, and is closed.
     *
     * @return list<array<string,mixed>>
     */
    public function all(UserEntity $user): array
    {
        $rows = $this->rows($user);
        $waiting = $this->waiting($rows, $this->pathEnrollments->forLearner($user));
        $ratings = $this->reviews->ratings(array_column($rows, 'id'));

        return array_map(static fn(array $c): array => $c + [
            'waiting_for' => $waiting[$c['id']] ?? null,
            'locked' => isset($waiting[$c['id']]),
            'rating' => $ratings[$c['id']] ?? null,
        ], $rows);
    }

    /** @return list<array<string,mixed>> */
    private function rows(UserEntity $user): array
    {
        $begun = $this->begun($user);
        $open = array_filter(
            $this->courses->all(),
            static fn(array $c): bool => $c['status'] === CourseEntity::PUBLISHED || ($c['status'] === CourseEntity::ARCHIVED && isset($begun[$c['id']])),
        );

        // Where this person is in each course: lessons finished, and when last seen.
        $done = [];
        $seen = [];
        foreach ($this->em->getRepository(LessonProgressEntity::class)->findBy(['user' => $user]) as $progress) {
            $id = (string) $progress->getLesson()->getSection()->getCourse()->getId();
            $done[$id] = ($done[$id] ?? 0) + ($progress->getCompletedAt() === null ? 0 : 1);
            $seen[$id] = max($seen[$id] ?? 0, $progress->getUpdatedAt()->getTimestamp());
        }

        return array_values(array_map(static function (array $c) use ($begun, $done, $seen): array {
            $enrollment = $begun[$c['id']] ?? null;
            $finished = $done[$c['id']] ?? 0;

            return $c + [
                'enrolled' => $enrollment !== null,
                'done' => $finished,
                'completed' => $enrollment !== null && $c['lessons_count'] > 0 && $finished >= $c['lessons_count'],
                'last_lesson_id' => $enrollment?->getLastLesson() === null ? null : (string) $enrollment->getLastLesson()->getId(),
                'last_seen_at' => $seen[$c['id']] ?? $enrollment?->getStartedAt()->getTimestamp(),
            ];
        }, $open));
    }

    public function find(mixed $id, WorkspaceEntity $workspace, UserEntity $user): ?CourseEntity
    {
        $course = $this->courses->find(CourseEntity::class, $id, $workspace);

        return $course !== null && $this->readable($course, $user) ? $course : null;
    }

    /** @return array<string,mixed> */
    public function view(CourseEntity $course, UserEntity $user): array
    {
        $enrollment = $this->enrollment($course, $user);

        $progress = [];
        foreach ($this->progressIn($course, $user) as $one) {
            $progress[(string) $one->getLesson()->getId()] = [
                'position_ms' => $one->getPositionMs(),
                'completed' => $one->getCompletedAt() !== null,
                'updated_at' => $one->getUpdatedAt()->getTimestamp(),
            ];
        }

        // A lesson still closed shows its title and kind only: what it holds comes once it opens.
        $waitingFor = $this->waitsFor($course, $user);
        $locked = $waitingFor === null ? $this->lockedInCourse($course, $user, null) : [];
        $view = $this->courses->view($course);
        foreach ($view['sections'] as &$section) {
            foreach ($section['lessons'] as &$lesson) {
                if ($waitingFor !== null || isset($locked[$lesson['id']])) {
                    $lesson = array_intersect_key($lesson, array_flip(['id', 'type', 'title', 'duration_ms'])) + ['locked' => true];
                } elseif (($lesson['type'] ?? null) === LessonEntity::WEBINAR && is_string($lesson['webinar_id'] ?? null)) {
                    $lesson['webinar'] = $this->webinars->lmsSummary($course->getWorkspace(), $lesson['webinar_id'], $user);
                } elseif (($lesson['type'] ?? null) === LessonEntity::SIMULATION && $this->simulations !== null) {
                    $simulation = $this->em->find(LessonEntity::class, new Id($lesson['id']));
                    if ($simulation instanceof LessonEntity) {
                        $lesson['simulation'] = $this->simulations->summaryForLearner($simulation, $user);
                    }
                }
            }
            unset($lesson);
        }
        unset($section);

        return $view + [
            'waiting_for' => $waitingFor,
            'enrolled' => $enrollment !== null,
            'last_lesson_id' => $enrollment?->getLastLesson() === null ? null : (string) $enrollment->getLastLesson()->getId(),
            'progress' => $progress,
            'completed' => $view['lessons_count'] > 0
                && count(array_filter($progress, static fn(array $p): bool => $p['completed'])) >= $view['lessons_count'],
            'rating' => $this->reviews->ratings([(string) $course->getId()])[(string) $course->getId()] ?? null,
            'pending_delta' => $this->courseVersions?->pendingDeltaForCourse($course, $user),
        ];
    }

    /**
     * A lesson of this course, or nothing: a lesson of another course is not reached through this one.
     * Asked for a person, a lesson still closed to them is refused.
     *
     * @throws LessonLocked
     */
    public function lesson(CourseEntity $course, string $id, ?UserEntity $user = null): ?LessonEntity
    {
        $lesson = $this->em->getRepository(LessonEntity::class)->find($id);
        if (!$lesson instanceof LessonEntity || $lesson->getSection()->getCourse() !== $course) {
            return null;
        }
        if ($user !== null && isset($this->locked($course, $user)[$id])) {
            throw $this->waitsFor($course, $user) === null ? new LessonLocked() : new LessonLocked(LessonLocked::COURSE);
        }

        return $lesson;
    }

    /**
     * The lessons still closed to a person, by id, when the course unlocks progressively: a lesson
     * opens once the one before is finished (a quiz passed). The first is open, and so is a lesson
     * already finished, the option set after.
     *
     * @return array<string,true>
     */
    public function locked(CourseEntity $course, UserEntity $user): array
    {
        return $this->lockedInCourse($course, $user, $this->waitsFor($course, $user));
    }

    /** @return array<string,true> */
    private function lockedInCourse(CourseEntity $course, UserEntity $user, ?string $waitingFor): array
    {
        // A course waiting in an ordered path is closed whole, whatever the way in.
        if ($waitingFor !== null) {
            return array_fill_keys(array_map(static fn(LessonEntity $l): string => (string) $l->getId(), $this->courses->lessons($course)), true);
        }
        if (!$course->isProgressive()) {
            return [];
        }
        $done = [];
        foreach ($this->progressIn($course, $user) as $progress) {
            if ($progress->getCompletedAt() !== null) {
                $done[(string) $progress->getLesson()->getId()] = true;
            }
        }
        $locked = [];
        $before = true;
        foreach ($this->courses->lessons($course) as $lesson) {
            $id = (string) $lesson->getId();
            if (!$before && !isset($done[$id])) {
                $locked[$id] = true;
            }
            $before = isset($done[$id]);
        }

        return $locked;
    }

    /**
     * A lesson opened, played to a point, or said finished by its button.
     * A video, a tutorial or an audio is finished at 90 % reached; a PDF, a
     * text or a link by the button. Opening a lesson starts the course.
     */
    public function record(CourseEntity $course, LessonEntity $lesson, UserEntity $user, ?int $positionMs, bool $done): void
    {
        $enrollment = $this->begin($course, $user);
        $wasCourseCompleted = $enrollment->getCompletedAt() !== null;
        $enrollment->open($lesson);

        $progress = $this->em->getRepository(LessonProgressEntity::class)->findOneBy(['lesson' => $lesson, 'user' => $user]);
        $wasNewProgress = $progress === null;
        if ($progress === null) {
            // Concurrent-safe lesson_progress creation (prevents HTTP 500 Duplicate entry 1062 on parallel opens).
            $this->em->getConnection()->executeStatement(
                'INSERT IGNORE INTO lesson_progress (id, workspace_id, lesson_id, user_id, position_ms, reached_ms, updated_at) VALUES (?, ?, ?, ?, 0, 0, ?)',
                [
                    (new Id())->getValue()->getBytes(),
                    $lesson->getWorkspace()->getId()->getValue()->getBytes(),
                    $lesson->getId()->getValue()->getBytes(),
                    $user->getId()->getValue()->getBytes(),
                    (new DateTimeImmutable())->format('Y-m-d H:i:s'),
                ],
                [
                    ParameterType::BINARY,
                    ParameterType::BINARY,
                    ParameterType::BINARY,
                    ParameterType::BINARY,
                    ParameterType::STRING,
                ],
            );
            $progress = $this->em->getRepository(LessonProgressEntity::class)->findOneBy(['lesson' => $lesson, 'user' => $user]);
            if ($progress === null) {
                $progress = new LessonProgressEntity($lesson, $user);
                $this->em->persist($progress);
            }
        }
        $wasLessonCompleted = $progress->getCompletedAt() !== null;
        if ($positionMs !== null) {
            $progress->play($positionMs);
        }
        $length = $this->lengthOf($lesson);
        // ponytail: the furthest point reached stands for « seen »; a jump to the end counts. Count the seconds played if that matters.
        // A quiz or Mirror N1 simulation is finished only once passed server-side, never by a manual button.
        $byButton = match ($lesson->getType()) {
            LessonEntity::QUIZ => $this->attempts->passed($lesson, $user),
            LessonEntity::SIMULATION => $this->simulations?->passed($lesson, $user) ?? false,
            LessonEntity::ROLEPLAY => $this->roleplayAttempts?->passed($lesson, $user) ?? false,
            default => $done,
        };
        $completedNow = $length !== null
            ? ($positionMs !== null && $positionMs >= self::DONE_AT * $length)
            : $byButton;
        if ($length !== null ? $progress->getReachedMs() >= self::DONE_AT * $length : $byButton) {
            if ($completedNow || $progress->getCompletedAt() === null) {
                $progress->finish();
            }
        }
        $this->em->flush();

        $enrollment->complete($this->finished($course, $user) ? ($enrollment->getCompletedAt() ?? new DateTimeImmutable()) : null);
        $this->em->flush();

        if ($progress->getCompletedAt() !== null && $completedNow) {
            $this->pathEnrollments->record($course, $user);
        }

        if ($wasNewProgress) {
            $this->xapi->recordLessonExperienced($course, $lesson, $user);
        }
        if (!$wasLessonCompleted && $progress->getCompletedAt() !== null) {
            $this->xapi->recordLessonCompleted($course, $lesson, $user);
        }
        if (!$wasCourseCompleted && $enrollment->getCompletedAt() !== null) {
            $this->xapi->recordCourseCompleted($course, $user);
        }
        if ($completedNow && $progress->getCompletedAt() !== null) {
            $this->courseVersions?->completeDeltaIfSatisfied($course, $lesson, $user);
        }
    }

    /**
     * Prepares a signed-in learner for a `webinar` lesson (Lot 10, PR 4): validates the lesson,
     * enrolls in the course if needed, records xAPI `experienced`, and returns the webinar slug.
     */
    public function prepareWebinarLessonRegistration(CourseEntity $course, LessonEntity $lesson, UserEntity $user): string
    {
        if ($lesson->getType() !== LessonEntity::WEBINAR || $lesson->getWebinarId() === null) {
            throw new \InvalidArgumentException('Cette leçon ne contient pas de webinaire.');
        }
        $summary = $this->webinars->lmsSummary($course->getWorkspace(), $lesson->getWebinarId(), $user);
        if ($summary === null) {
            throw new \InvalidArgumentException('Le webinaire associé est introuvable.');
        }

        $this->enroll($course, $user);
        $this->record($course, $lesson, $user, null, false);

        return (string) $summary['slug'];
    }

    /**
     * Automatically marks every LMS lesson linked to a live agent/webinar as completed for a signed-in employee
     * once their live onboarding/webinar session concludes (unlocking progressive lessons, Paths & Certificates).
     */
    public function completeWebinarLessonsForUser(WorkspaceEntity $workspace, string $webinarId, string $userId): int
    {
        $user = $this->em->getRepository(UserEntity::class)->find($userId);
        if (!$user instanceof UserEntity) {
            return 0;
        }
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $lessonIds = $this->em->getConnection()->fetchFirstColumn(
            'SELECT l.id FROM lesson l WHERE l.workspace_id = ? AND l.webinar_id = ?',
            [$wsBytes, strtolower(trim($webinarId))],
            [ParameterType::BINARY, ParameterType::STRING],
        );
        if ($lessonIds === []) {
            return 0;
        }

        $completed = 0;
        foreach ($lessonIds as $rawLid) {
            $lid = \Ramsey\Uuid\Uuid::fromBytes((string) $rawLid)->toString();
            $lesson = $this->em->getRepository(LessonEntity::class)->find($lid);
            if (!$lesson instanceof LessonEntity) {
                continue;
            }
            $course = $lesson->getSection()->getCourse();
            if ($course->getWorkspace()->getId()->getValue()->toString() !== $workspace->getId()->getValue()->toString()) {
                continue;
            }
            if (!$this->readable($course, $user)) {
                continue;
            }
            if ($this->enrollment($course, $user) === null && $this->waitsFor($course, $user) !== null) {
                continue;
            }
            $this->record($course, $lesson, $user, null, true);
            $completed++;
        }

        return $completed;
    }

    /** How long a lesson that plays lasts; null for what is finished by its button, or a length unknown. */
    private function lengthOf(LessonEntity $lesson): ?int
    {
        $ms = match ($lesson->getType()) {
            LessonEntity::TUTORIAL => $lesson->getVideo()?->getDurationMs(),
            LessonEntity::VIDEO, LessonEntity::AUDIO => $lesson->getFile()?->getDurationMs(),
            default => null,
        };

        return $ms > 0 ? (int) $ms : null;
    }

    /** Every lesson of the course as it is now finished: a lesson added later is still to do. */
    private function finished(CourseEntity $course, UserEntity $user): bool
    {
        $sections = $this->em->getRepository(CourseSectionEntity::class)->findBy(['course' => $course]);
        $total = $sections === [] ? 0 : count($this->em->getRepository(LessonEntity::class)->findBy(['section' => $sections]));
        $done = count(array_filter($this->progressIn($course, $user), static fn(LessonProgressEntity $p): bool => $p->getCompletedAt() !== null));

        return $total > 0 && $done >= $total;
    }

    /**
     * @return list<LessonProgressEntity>
     */
    private function progressIn(CourseEntity $course, UserEntity $user): array
    {
        return $this->em->createQueryBuilder()->select('p')
            ->from(LessonProgressEntity::class, 'p')->join('p.lesson', 'l')->join('l.section', 's')
            ->where('p.user = :learner AND s.course = :course')
            ->setParameter('learner', $user->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->setParameter('course', $course->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->getQuery()->getResult();
    }

    /**
     * « Start »: once, whatever the number of clicks; refused while the course waits in a path.
     *
     * @throws LessonLocked
     */
    public function enroll(CourseEntity $course, UserEntity $user): void
    {
        if ($this->waitsFor($course, $user) !== null) {
            throw new LessonLocked(LessonLocked::COURSE);
        }
        $this->begin($course, $user);
    }

    private function begin(CourseEntity $course, UserEntity $user): EnrollmentEntity
    {
        $existing = $this->enrollment($course, $user);
        if ($existing !== null) {
            return $existing;
        }

        // Explicit enrollment and the first progress event can arrive together.
        // The course and all related path editions belong to one commitment.
        return $this->em->getConnection()->transactional(function (\Doctrine\DBAL\Connection $db) use ($course, $user): EnrollmentEntity {
            $this->pathEnrollments->start($course, $user);
            $db->executeStatement(
                'INSERT INTO enrollment (id, workspace_id, course_id, user_id, started_at)
                 VALUES (UUID_TO_BIN(?), UUID_TO_BIN(?), UUID_TO_BIN(?), UUID_TO_BIN(?), UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE started_at=started_at',
                [(string) new Id(), (string) $course->getWorkspace()->getId(), (string) $course->getId(), (string) $user->getId()],
            );

            // The INSERT may have waited on another tab's commit. Read the
            // current row even if this transaction's snapshot predates it.
            return $this->em->createQueryBuilder()->select('e')->from(EnrollmentEntity::class, 'e')
                ->where('e.course = :course AND e.user = :learner')
                ->setParameter('course', $course->getId()->getValue()->getBytes(), ParameterType::BINARY)
                ->setParameter('learner', $user->getId()->getValue()->getBytes(), ParameterType::BINARY)
                ->getQuery()->setLockMode(\Doctrine\DBAL\LockMode::PESSIMISTIC_READ)
                ->getOneOrNullResult() ?? throw new \RuntimeException('Enrollment could not be read.');
        });
    }

    public function readable(CourseEntity $course, UserEntity $user): bool
    {
        // Who is not of the company reads only a course they bought on the market place (lot 6, palier 6, PR 3),
        // published or archived since: what was paid stays theirs.
        if (!$this->isMember($course, $user)) {
            return $this->hasBought($course, $user);
        }

        return match ($course->getStatus()) {
            CourseEntity::PUBLISHED => true,
            CourseEntity::ARCHIVED => $this->enrollment($course, $user) !== null,
            default => false,
        };
    }

    private function isMember(CourseEntity $course, UserEntity $user): bool
    {
        return (bool) $this->em->getConnection()->fetchOne(
            // Its owner, or a member.
            "SELECT 1 FROM workspace w WHERE w.id = ? AND (w.owner_id = ? OR EXISTS (SELECT 1 FROM workspace_membership m WHERE m.workspace_id = w.id AND m.user_id = ? AND m.status = 'active'))",
            [$course->getWorkspace()->getId()->getValue()->getBytes(), $user->getId()->getValue()->getBytes(), $user->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY],
        );
    }

    private function hasBought(CourseEntity $course, UserEntity $user): bool
    {
        return (bool) $this->em->getConnection()->fetchOne(
            "SELECT 1 FROM purchase_item i JOIN purchase p ON p.id = i.purchase_id AND p.status = 'paid' WHERE i.course_id = ? AND p.user_id = ? AND " . PurchaseAccess::NOT_REFUNDED . ' LIMIT 1',
            [$course->getId()->getValue()->getBytes(), $user->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
    }

    /**
     * Whether a video or a file is shown by a lesson this person may read.
     * Whether it may be taken away is asked apart: see downloadable().
     */
    public function shows(MediaAssetEntity|CourseFileEntity $content, UserEntity $user): bool
    {
        foreach ($this->lessonsOf($content) as $lesson) {
            if ($this->opens($lesson, $user)) {
                return true;
            }
        }

        return false;
    }

    /** A lesson a person may read: its course readable, and the lesson not still closed to them. */
    private function opens(LessonEntity $lesson, UserEntity $user): bool
    {
        $course = $lesson->getSection()->getCourse();

        return $this->readable($course, $user) && !isset($this->locked($course, $user)[(string) $lesson->getId()]);
    }

    /** A file a person may take away: a resource, or the file of a lesson the creator let go. */
    public function downloadable(CourseFileEntity $file, UserEntity $user): bool
    {
        if ($file->getKind() === CourseFileEntity::ATTACHMENT) {
            return $this->shows($file, $user);
        }
        foreach ($this->lessonsOf($file) as $lesson) {
            if ($lesson->getFile() === $file && $lesson->isDownloadable() && $this->opens($lesson, $user)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<LessonEntity> */
    private function lessonsOf(MediaAssetEntity|CourseFileEntity $content): array
    {
        if ($content instanceof MediaAssetEntity) {
            return $this->em->getRepository(LessonEntity::class)->findBy(['video' => $content]);
        }
        $lessons = $this->em->getRepository(LessonEntity::class)->findBy(['file' => $content]);
        foreach ($this->em->getRepository(LessonResourceEntity::class)->findBy(['file' => $content]) as $resource) {
            $lessons[] = $resource->getLesson();
        }

        return $lessons;
    }

    private function enrollment(CourseEntity $course, UserEntity $user): ?EnrollmentEntity
    {
        return $this->em->getRepository(EnrollmentEntity::class)->findOneBy(['course' => $course, 'user' => $user]);
    }

    /** @return array<string,EnrollmentEntity> The courses this person began, by their id. */
    private function begun(UserEntity $user): array
    {
        $begun = [];
        foreach ($this->em->getRepository(EnrollmentEntity::class)->findBy(['user' => $user]) as $enrollment) {
            $begun[(string) $enrollment->getCourse()->getId()] = $enrollment;
        }

        return $begun;
    }

    /**
     * The course this one waits for, in an ordered path published, or null: a course opens once
     * the one before it in each such path is finished; a course already begun stays open.
     */
    public function waitsFor(CourseEntity $course, UserEntity $user): ?string
    {
        $pinned = $this->pathEnrollments->forLearner($user, $course->getWorkspace());
        $inPath = $this->em->getRepository(LearningPathItemEntity::class)->count(['course' => $course]) > 0;

        return $inPath || $pinned ? ($this->waiting($this->rows($user), $pinned)[(string) $course->getId()] ?? null) : null;
    }

    /**
     * The same prerequisites apply in the path, catalogue, direct enrollment and lesson routes.
     * Never reveal a withdrawn title or silently waive an outstanding frozen requirement.
     *
     * @param list<array<string,mixed>> $rows
     * @param array<string,array<string,mixed>> $pinned
     * @return array<string,string>
     */
    private function waiting(array $rows, array $pinned): array
    {
        $byId = array_column($rows, null, 'id');
        $waiting = [];
        $ordered = [];
        foreach ($pinned as $id => $path) {
            if ($path['ordered']) {
                $ordered[$id] = $path['courses'];
            }
        }
        $items = $this->em->createQueryBuilder()->select('i', 'p')->from(LearningPathItemEntity::class, 'i')->join('i.path', 'p')
            ->where('p.status = :published')->andWhere('p.ordered = :ordered')
            ->setParameter('published', LearningPathEntity::PUBLISHED)->setParameter('ordered', true)
            ->orderBy('p.id.value')->addOrderBy('i.position')->getQuery()->getResult();
        foreach ($items as $item) {
            $id = (string) $item->getPath()->getId();
            $cid = (string) $item->getCourse()->getId();
            if (!isset($pinned[$id]) && isset($byId[$cid])) {
                $ordered[$id][] = $byId[$cid];
            }
        }
        foreach ($ordered as $items) {
            $firstRequired = null;
            foreach ($items as $item) {
                $row = $byId[$item['id']] ?? null;
                if ($firstRequired !== null && $row !== null && !$row['enrolled']) {
                    $waiting[$item['id']] ??= $firstRequired;
                }
                if (!$item['completed']) {
                    $firstRequired ??= $row === null ? 'Formation indisponible' : (string) $item['title'];
                }
            }
        }

        return $waiting;
    }
}
