<?php

declare(strict_types=1);

namespace Learning\Application;

use Billing\Application\Services\PlanEntitlements;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\CourseVersionEntity;
use Learning\Domain\Entities\DeltaAssignmentEntity;
use Learning\Domain\Entities\EnrollmentEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\LessonProgressEntity;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ProviderNames;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Notifications\Notifications;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 14, PR 14.1: Course versioning (Minor / Major), Brief C16 freshness badge,
 * automatic idempotent Delta Recertification (`delta_assignment`), and immutable
 * versioned certificates (`v1` stays valid forever when `v2` is earned).
 */
class CourseVersions
{
    public function __construct(
        private EntityManagerInterface $em,
        private PlanEntitlements $entitlements,
        private Certificates $certificates,
        private Notifications $notifications,
    ) {
    }

    /**
     * Publishes a Minor or Major update of a published course.
     * - Minor: bumps `v1.0 -> v1.1`, zero delta assignments (allowed on all tiers).
     * - Major: enforces `PlanEntitlements::FEATURE_RECERTIFICATION_DELTA` (Pro/Enterprise),
     *   bumps `v1.x -> v2.0`, creates idempotent `delta_assignment` rows for every learner
     *   who already completed/certified on a prior version, targeting ONLY the changed lessons.
     *
     * @param list<string> $changedLessonIds
     * @return array<string,mixed>
     */
    public function publishVersion(
        CourseEntity $course,
        UserEntity $by,
        string $kind,
        ?string $changelog,
        array $changedLessonIds = [],
        ?int $dueDays = 14,
    ): array {
        if ($course->getStatus() !== CourseEntity::PUBLISHED) {
            throw new InvalidArgumentException('Seule une formation publiée peut recevoir une nouvelle version.');
        }

        $cleanKind = strtolower(trim($kind));
        if (!in_array($cleanKind, [CourseVersionEntity::KIND_MINOR, CourseVersionEntity::KIND_MAJOR], true)) {
            throw new InvalidArgumentException('Le type de mise à jour doit être « minor » ou « major ».');
        }

        $workspace = $course->getWorkspace();
        if ($cleanKind === CourseVersionEntity::KIND_MAJOR) {
            $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_RECERTIFICATION_DELTA);
        }

        // Validate changed lesson IDs belong to this course.
        $courseLessonIds = $this->courseLessonIds($course);
        $validSet = array_flip($courseLessonIds);
        $filteredLessons = [];
        foreach ($changedLessonIds as $rawId) {
            if (is_string($rawId) && isset($validSet[trim($rawId)])) {
                $filteredLessons[] = trim($rawId);
            }
        }
        $filteredLessons = array_values(array_unique($filteredLessons));
        if ($cleanKind === CourseVersionEntity::KIND_MAJOR && $filteredLessons === []) {
            // Default to all lessons if creator didn't pick specific ones.
            $filteredLessons = $courseLessonIds;
        }

        // Ensure an initial v1.0 record exists in history before bumping.
        $existingCount = $this->em->getRepository(CourseVersionEntity::class)->count(['course' => $course]);
        if ($existingCount === 0) {
            $initial = new CourseVersionEntity(
                $course,
                $course->getCurrentVersion(),
                $course->getCurrentMinor(),
                CourseVersionEntity::KIND_INITIAL,
                'Publication initiale',
                [],
                $course->getPublishedBy() ?? $by,
            );
            $this->em->persist($initial);
        }

        $previousMajor = $course->getCurrentVersion();
        if ($cleanKind === CourseVersionEntity::KIND_MAJOR) {
            $course->bumpMajor();
        } else {
            $course->bumpMinor();
        }

        $version = new CourseVersionEntity(
            $course,
            $course->getCurrentVersion(),
            $course->getCurrentMinor(),
            $cleanKind,
            $changelog !== null ? ProviderNames::hide($changelog) : null,
            $filteredLessons,
            $by,
        );
        $this->em->persist($version);
        $this->em->flush();

        $deltaAssigned = 0;
        if ($cleanKind === CourseVersionEntity::KIND_MAJOR && $filteredLessons !== []) {
            $deltaAssigned = $this->assignDeltasIdempotently($course, $version, $previousMajor, $filteredLessons, $dueDays);
        }

        return [
            'version' => $this->presentVersion($version, $deltaAssigned, 0),
            'freshness' => $course->freshness(),
            'delta_assigned_count' => $deltaAssigned,
        ];
    }

    /**
     * Version history of a course with Unix timestamps (`published_at`) and delta stats.
     *
     * @return array{freshness:array<string,mixed>,delta_enabled:bool,versions:list<array<string,mixed>>}
     */
    public function history(CourseEntity $course): array
    {
        /** @var list<CourseVersionEntity> $versions */
        $versions = $this->em->getRepository(CourseVersionEntity::class)->findBy(
            ['course' => $course],
            ['versionNumber' => 'DESC', 'minorNumber' => 'DESC', 'publishedAt' => 'DESC'],
        );

        $stats = [];
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT course_version_id, COUNT(*) AS total, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS done FROM delta_assignment WHERE course_id = ? GROUP BY course_version_id',
            [DeltaAssignmentEntity::STATUS_COMPLETED, $course->getId()->getValue()->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        foreach ($rows as $row) {
            $vid = Uuid::fromBytes((string) $row['course_version_id'])->toString();
            $stats[$vid] = ['total' => (int) $row['total'], 'done' => (int) $row['done']];
        }

        return [
            'freshness' => $course->freshness(),
            'delta_enabled' => $this->entitlements->enabled($course->getWorkspace(), PlanEntitlements::FEATURE_RECERTIFICATION_DELTA),
            'versions' => array_map(
                fn(CourseVersionEntity $v): array => $this->presentVersion(
                    $v,
                    $stats[(string) $v->getId()]['total'] ?? 0,
                    $stats[(string) $v->getId()]['done'] ?? 0,
                ),
                $versions,
            ),
        ];
    }

    /**
     * Pending delta recertification for a learner on a specific course (or null if up to date).
     * All dates are Unix timestamps in seconds.
     *
     * @return array<string,mixed>|null
     */
    public function pendingDeltaForCourse(CourseEntity $course, UserEntity $user): ?array
    {
        /** @var DeltaAssignmentEntity|null $delta */
        $delta = $this->em->getRepository(DeltaAssignmentEntity::class)->findOneBy(
            [
                'workspace' => $course->getWorkspace(),
                'course' => $course,
                'user' => $user,
                'status' => DeltaAssignmentEntity::STATUS_PENDING,
            ],
            ['toVersion' => 'DESC', 'assignedAt' => 'DESC'],
        );

        return $delta === null ? null : $this->presentDelta($delta);
    }

    /**
     * All pending delta recertifications for a learner in a workspace.
     *
     * @return list<array<string,mixed>>
     */
    public function pendingDeltasForUser(WorkspaceEntity $workspace, UserEntity $user): array
    {
        /** @var list<DeltaAssignmentEntity> $deltas */
        $deltas = $this->em->getRepository(DeltaAssignmentEntity::class)->findBy(
            [
                'workspace' => $workspace,
                'user' => $user,
                'status' => DeltaAssignmentEntity::STATUS_PENDING,
            ],
            ['dueAt' => 'ASC', 'assignedAt' => 'DESC'],
        );

        return array_map(fn(DeltaAssignmentEntity $d): array => $this->presentDelta($d), $deltas);
    }

    /**
     * Checks if completing `$completedLesson` satisfies a learner's pending `delta_assignment`
     * on `$course`. If every changed lesson has been completed on/after the delta assignment
     * timestamp, marks the delta completed and issues a brand-new immutable v{N} certificate
     * (leaving the learner's v1 certificate 100% untouched and valid).
     *
     * @return array{delta_id:string,to_version:int,certificate_code:?string}|null
     */
    public function completeDeltaIfSatisfied(CourseEntity $course, LessonEntity $completedLesson, UserEntity $user): ?array
    {
        /** @var DeltaAssignmentEntity|null $delta */
        $delta = $this->em->getRepository(DeltaAssignmentEntity::class)->findOneBy(
            [
                'workspace' => $course->getWorkspace(),
                'course' => $course,
                'user' => $user,
                'status' => DeltaAssignmentEntity::STATUS_PENDING,
            ],
            ['toVersion' => 'DESC'],
        );
        if ($delta === null) {
            return null;
        }

        $targetIds = $delta->getLessonIds();
        if ($targetIds === []) {
            return null;
        }
        $completedId = (string) $completedLesson->getId();
        if (!in_array($completedId, $targetIds, true)) {
            return null;
        }

        // Verify every changed lesson in the delta has been genuinely re-completed AT OR AFTER delta assignment:
        // - Quiz: a passed `quiz_attempt` submitted >= assigned_at
        // - Simulation: a passed `simulation_attempt` completed >= assigned_at
        // - Text/PDF/Link/Video/Audio/Webinar: `lesson_progress` with `completed_at IS NOT NULL` AND `updated_at >= assigned_at`
        $assignedStr = $delta->getAssignedAt()->format('Y-m-d H:i:s');
        $assignedTs = $delta->getAssignedAt()->getTimestamp();
        $userBytes = $user->getId()->getValue()->getBytes();
        $conn = $this->em->getConnection();
        foreach ($targetIds as $lid) {
            $lessonBytes = Uuid::fromString($lid)->getBytes();
            $lessonType = $conn->fetchOne(
                'SELECT type FROM lesson WHERE id = ?',
                [$lessonBytes],
                [ParameterType::BINARY],
            );
            if ($lessonType === LessonEntity::QUIZ) {
                $passedAfter = $conn->fetchOne(
                    'SELECT 1 FROM quiz_attempt a JOIN quiz q ON q.id = a.quiz_id WHERE q.lesson_id = ? AND a.user_id = ? AND a.passed = 1 AND a.submitted_at >= ? LIMIT 1',
                    [$lessonBytes, $userBytes, $assignedStr],
                    [ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING],
                );
                if ($passedAfter === false) {
                    return null;
                }
                continue;
            }
            if ($lessonType === LessonEntity::SIMULATION) {
                $passedAfter = $conn->fetchOne(
                    'SELECT 1 FROM simulation_attempt WHERE lesson_id = ? AND user_id = ? AND passed = 1 AND completed_at >= ? LIMIT 1',
                    [$lessonBytes, $userBytes, $assignedStr],
                    [ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING],
                );
                if ($passedAfter === false) {
                    return null;
                }
                continue;
            }
            $row = $conn->fetchAssociative(
                'SELECT completed_at, updated_at FROM lesson_progress WHERE lesson_id = ? AND user_id = ?',
                [$lessonBytes, $userBytes],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            if ($row === false || $row['completed_at'] === null) {
                return null;
            }
            $updatedTs = (new DateTimeImmutable((string) $row['updated_at']))->getTimestamp();
            if ($updatedTs < $assignedTs) {
                return null;
            }
        }

        $delta->markCompleted();
        $this->em->flush();

        // Issue a brand-new immutable v{N} certificate (leaving v1 untouched!).
        $code = $this->certificates->issueForCourseVersion($course, $user, $delta->getCourseVersion());

        return [
            'delta_id' => (string) $delta->getId(),
            'to_version' => $delta->getToVersion(),
            'certificate_code' => $code,
        ];
    }

    /**
     * Idempotently assigns delta recertifications to all learners in the workspace
     * who previously completed or were certified on a version `< $version->getVersionNumber()`.
     *
     * @param list<string> $lessonIds
     */
    private function assignDeltasIdempotently(
        CourseEntity $course,
        CourseVersionEntity $version,
        int $fromVersion,
        array $lessonIds,
        ?int $dueDays,
    ): int {
        $conn = $this->em->getConnection();
        $wsBytes = $course->getWorkspace()->getId()->getValue()->getBytes();
        $courseBytes = $course->getId()->getValue()->getBytes();

        // Find all distinct user IDs who either hold a certificate on this course (< new version)
        // or have a completed enrollment on this course.
        $userBytesList = $conn->fetchFirstColumn(
            "SELECT DISTINCT user_id FROM (
                SELECT user_id FROM certificate WHERE workspace_id = ? AND item_kind = 'course' AND item_id = ? AND version_number < ? AND revoked_at IS NULL
                UNION
                SELECT user_id FROM enrollment WHERE workspace_id = ? AND course_id = ? AND completed_at IS NOT NULL
            ) AS certified_learners",
            [$wsBytes, $courseBytes, $version->getVersionNumber(), $wsBytes, $courseBytes],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::INTEGER, ParameterType::BINARY, ParameterType::BINARY],
        );

        if ($userBytesList === []) {
            return 0;
        }

        $now = new DateTimeImmutable();
        $dueAt = ($dueDays !== null && $dueDays > 0)
            ? $now->modify('+' . min(365, $dueDays) . ' days')->format('Y-m-d H:i:s')
            : null;
        $nowStr = $now->format('Y-m-d H:i:s');
        $lessonsJson = json_encode($lessonIds, JSON_THROW_ON_ERROR);
        $versionBytes = $version->getId()->getValue()->getBytes();
        $inserted = 0;

        foreach ($userBytesList as $uBytes) {
            $affected = $conn->executeStatement(
                'INSERT IGNORE INTO delta_assignment (id, workspace_id, course_id, course_version_id, user_id, from_version, to_version, lesson_ids, status, due_at, assigned_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    (new Id())->getValue()->getBytes(),
                    $wsBytes,
                    $courseBytes,
                    $versionBytes,
                    $uBytes,
                    $fromVersion,
                    $version->getVersionNumber(),
                    $lessonsJson,
                    DeltaAssignmentEntity::STATUS_PENDING,
                    $dueAt,
                    $nowStr,
                    $nowStr,
                    $nowStr,
                ],
                [
                    ParameterType::BINARY,
                    ParameterType::BINARY,
                    ParameterType::BINARY,
                    ParameterType::BINARY,
                    ParameterType::BINARY,
                    ParameterType::INTEGER,
                    ParameterType::INTEGER,
                    ParameterType::STRING,
                    ParameterType::STRING,
                    ParameterType::STRING,
                    ParameterType::STRING,
                    ParameterType::STRING,
                    ParameterType::STRING,
                ],
            );
            if ($affected > 0) {
                $inserted++;
                $this->notifications->notify(
                    Uuid::fromBytes((string) $uBytes)->toString(),
                    (string) $course->getWorkspace()->getId(),
                    'delta_recertification',
                    sprintf('%s (%s)', $course->getTitle(), $version->label()),
                    '/app/learn/' . $course->getId(),
                );
            }
        }

        return $inserted;
    }

    /** @return list<string> */
    private function courseLessonIds(CourseEntity $course): array
    {
        $rows = $this->em->getConnection()->fetchFirstColumn(
            'SELECT l.id FROM lesson l JOIN course_section s ON s.id = l.course_section_id WHERE s.course_id = ? ORDER BY s.position ASC, l.position ASC',
            [$course->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );

        return array_map(static fn(mixed $b): string => Uuid::fromBytes((string) $b)->toString(), $rows);
    }

    /** @return array<string,mixed> */
    private function presentVersion(CourseVersionEntity $v, int $deltaAssigned, int $deltaCompleted): array
    {
        return [
            'id' => (string) $v->getId(),
            'version_number' => $v->getVersionNumber(),
            'minor_number' => $v->getMinorNumber(),
            'label' => $v->label(),
            'kind' => $v->getKind(),
            'changelog' => $v->getChangelog(),
            'changed_lesson_ids' => $v->getChangedLessonIds(),
            'published_at' => $v->getPublishedAt()->getTimestamp(),
            'delta_assigned' => $deltaAssigned,
            'delta_completed' => $deltaCompleted,
        ];
    }

    /** @return array<string,mixed> */
    private function presentDelta(DeltaAssignmentEntity $d): array
    {
        return [
            'id' => (string) $d->getId(),
            'course_id' => (string) $d->getCourse()->getId(),
            'course_title' => ProviderNames::hide($d->getCourse()->getTitle()),
            'version_label' => $d->getCourseVersion()->label(),
            'changelog' => $d->getCourseVersion()->getChangelog(),
            'from_version' => $d->getFromVersion(),
            'to_version' => $d->getToVersion(),
            'lesson_ids' => $d->getLessonIds(),
            'status' => $d->getStatus(),
            'assigned_at' => $d->getAssignedAt()->getTimestamp(),
            'due_at' => $d->getDueAt()?->getTimestamp(),
            'completed_at' => $d->getCompletedAt()?->getTimestamp(),
        ];
    }
}
