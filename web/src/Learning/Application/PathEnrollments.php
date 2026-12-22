<?php

declare(strict_types=1);

namespace Learning\Application;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LearningPathEntity;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Membership of a published path starts on assignment or the first real course enrollment.
 * Keep the programme independent from the editor. Access to course material is always checked
 * by the current catalogue. No user answer, signed URL, or media blob belongs in this snapshot.
 */
final class PathEnrollments
{
    public function __construct(private Connection $db, private WorkspaceScope $scope)
    {
    }

    /**
     * A learner can still need a course that was removed from the current edition.
     * Withdrawal and suspension are reversible. Only deletion of the path drops its snapshots.
     * Synchronise with the course read in saveItems before removing required lessons.
     *
     * @param list<string>|null $lessonIds null for the whole course
     */
    public function removeIfUnused(CourseEntity $course, ?array $lessonIds, callable $remove): void
    {
        $this->db->transactional(function () use ($course, $lessonIds, $remove): void {
            $where = [(string) $course->getWorkspace()->getId(), (string) $course->getId()];
            $this->db->fetchOne('SELECT id FROM course WHERE workspace_id=UUID_TO_BIN(?) AND id=UUID_TO_BIN(?) FOR UPDATE', $where);
            $filter = '';
            if ($lessonIds !== null) {
                $filter = ' AND JSON_OVERLAPS(i.lesson_ids, ?)';
                $where[] = json_encode($lessonIds, JSON_THROW_ON_ERROR);
            }
            $inUse = $this->db->fetchOne(
                "SELECT 1 FROM learning_path_enrollment_item i
                 JOIN workspace w ON w.id=i.workspace_id
                 WHERE i.workspace_id=UUID_TO_BIN(?) AND i.course_id=UUID_TO_BIN(?) AND i.completed_at IS NULL
                   AND (w.owner_id=i.user_id OR EXISTS (
                       SELECT 1 FROM workspace_membership m WHERE m.workspace_id=i.workspace_id
                       AND m.user_id=i.user_id AND m.status IN ('active','suspended'))) {$filter}
                 LIMIT 1 FOR SHARE OF i",
                $where,
            );
            if ($inUse) {
                throw new InvalidArgumentException('Un inscrit a encore besoin de ce contenu, même si le parcours est retiré temporairement. Dupliquez la formation pour modifier le programme des prochains inscrits.');
            }
            $remove();
        });
    }

    /** An assignment pins a path even when another path currently prevents the first course opening. */
    public function assign(LearningPathEntity $path, UserEntity $user): void
    {
        $this->pin($path->getWorkspace(), $user, (string) $path->getId(), null);
    }

    public function start(CourseEntity $course, UserEntity $user): void
    {
        $this->pin($course->getWorkspace(), $user, null, (string) $course->getId());
    }

    private function pin(WorkspaceEntity $workspace, UserEntity $user, ?string $pathId, ?string $courseId): void
    {
        $wid = (string) $workspace->getId();
        $uid = (string) $user->getId();
        $this->db->transactional(function () use ($wid, $uid, $pathId, $courseId): void {
            // Readers of one edition can enroll together. The editor takes an
            // exclusive lock on that row before changing titles or course order.
            $where = $pathId !== null ? 'p.id=UUID_TO_BIN(?)'
                : 'EXISTS (SELECT 1 FROM learning_path_item i WHERE i.workspace_id=p.workspace_id AND i.path_id=p.id AND i.course_id=UUID_TO_BIN(?))';
            $ids = $this->db->fetchFirstColumn(
                "SELECT BIN_TO_UUID(p.id) FROM learning_path p
                 WHERE p.workspace_id=UUID_TO_BIN(?) AND p.status='published' AND {$where}
                   AND EXISTS (SELECT 1 FROM workspace w WHERE w.id=p.workspace_id AND
                         (w.owner_id=UUID_TO_BIN(?) OR EXISTS (
                             SELECT 1 FROM workspace_membership m WHERE m.workspace_id=w.id
                             AND m.user_id=UUID_TO_BIN(?) AND m.status='active')))
                 ORDER BY p.id FOR SHARE OF p",
                [$wid, $pathId ?? $courseId, $uid, $uid],
            );
            foreach ($ids as $id) {
                // The unique enrollment key also arbitrates two tabs of one
                // learner, without taking a gap lock before the insert.
                $added = $this->db->executeStatement(
                    "INSERT INTO learning_path_enrollment
                        (workspace_id, path_id, user_id, version_number, title, description, ordered, started_at)
                     SELECT workspace_id, id, UUID_TO_BIN(?), revision, title, description, ordered, UTC_TIMESTAMP()
                     FROM learning_path WHERE workspace_id=UUID_TO_BIN(?) AND id=UUID_TO_BIN(?) AND status='published'
                     ON DUPLICATE KEY UPDATE started_at=learning_path_enrollment.started_at",
                    [$uid, $wid, $id],
                );
                if ($added === 1) {
                    $this->saveItems($wid, $id, $uid);
                }
            }
        });
    }

    /** Called with the editor's path lock. Preserve prior study, including courses added later.
     * A public course purchase by itself never enrolls someone in a company's internal path.
     */
    public function recognisePriorStudy(LearningPathEntity $path): void
    {
        $wid = (string) $path->getWorkspace()->getId();
        $pid = (string) $path->getId();
        $added = $this->db->executeStatement(<<<'SQL'
            INSERT INTO learning_path_enrollment
                (workspace_id, path_id, user_id, version_number, title, description, ordered, started_at)
            SELECT p.workspace_id, p.id, u.user_id, p.revision, p.title, p.description, p.ordered, UTC_TIMESTAMP()
            FROM learning_path p
            JOIN workspace w ON w.id=p.workspace_id
            JOIN learning_path_item i ON i.path_id=p.id AND i.workspace_id=p.workspace_id
            JOIN enrollment u ON u.course_id=i.course_id AND u.workspace_id=p.workspace_id
            LEFT JOIN learning_path_enrollment e ON e.path_id=p.id AND e.user_id=u.user_id
            WHERE p.workspace_id=UUID_TO_BIN(?) AND p.id=UUID_TO_BIN(?) AND p.status='published'
              AND e.path_id IS NULL AND (w.owner_id=u.user_id OR EXISTS (
                  SELECT 1 FROM workspace_membership m WHERE m.workspace_id=w.id
                  AND m.user_id=u.user_id AND m.status='active'))
            GROUP BY p.id, u.user_id
            SQL, [$wid, $pid]);
        if ($added > 0) {
            $this->saveItems($wid, $pid, null, $path->getRevision());
        }
    }

    private function saveItems(string $wid, string $pid, ?string $uid, ?int $revision = null): void
    {
        $criteria = $uid === null ? 'AND e.version_number=?' : 'AND e.user_id=UUID_TO_BIN(?)';
        $onlyNew = $uid === null ? 'AND NOT EXISTS (
            SELECT 1 FROM learning_path_enrollment_item prior
            WHERE prior.path_id=e.path_id AND prior.user_id=e.user_id
        )' : '';
        $this->db->executeStatement(sprintf(<<<'SQL'
            INSERT INTO learning_path_enrollment_item
                (workspace_id, path_id, user_id, course_id, position, title, subtitle, course_version, course_minor,
                 duration_ms, lesson_ids, done, completed_at)
            SELECT e.workspace_id, e.path_id, e.user_id, c.id, i.position, c.title, c.subtitle, c.current_version, c.current_minor,
                   SUM(COALESCE(f.duration_ms, 0) + COALESCE(m.duration_ms, 0)),
                   IF(COUNT(l.id)=0, JSON_ARRAY(), JSON_ARRAYAGG(BIN_TO_UUID(l.id))),
                   COUNT(lp.completed_at), IF(COUNT(l.id)>0 AND COUNT(l.id)=COUNT(lp.completed_at), MAX(lp.completed_at), NULL)
            FROM learning_path_enrollment e
            JOIN learning_path_item i ON i.path_id=e.path_id AND i.workspace_id=e.workspace_id
            JOIN course c ON c.id=i.course_id AND c.workspace_id=e.workspace_id
                AND (c.status='published' OR (c.status='archived' AND EXISTS (
                    SELECT 1 FROM enrollment own WHERE own.course_id=c.id AND own.user_id=e.user_id AND own.workspace_id=e.workspace_id)))
            LEFT JOIN (course_section s INNER JOIN lesson l ON l.course_section_id=s.id AND l.workspace_id=s.workspace_id)
                ON s.course_id=c.id AND s.workspace_id=e.workspace_id
            LEFT JOIN course_file f ON f.id=l.course_file_id AND f.workspace_id=e.workspace_id
            LEFT JOIN media_asset m ON m.id=l.media_asset_id AND m.workspace_id=e.workspace_id
            LEFT JOIN lesson_progress lp ON lp.lesson_id=l.id AND lp.user_id=e.user_id AND lp.workspace_id=e.workspace_id
            WHERE e.workspace_id=UUID_TO_BIN(?) AND e.path_id=UUID_TO_BIN(?)
                %s %s
            GROUP BY e.workspace_id, e.path_id, e.user_id, c.id, i.position
            SQL, $criteria, $onlyNew), [$wid, $pid, $uid ?? $revision]);
    }

    /** Progress on a new lesson cannot stand in for one of the original requirements. */
    public function record(CourseEntity $course, UserEntity $user): void
    {
        $this->db->executeStatement(<<<'SQL'
            UPDATE learning_path_enrollment_item p
            JOIN (
                SELECT i.workspace_id, i.path_id, i.user_id, i.course_id,
                       COUNT(lp.completed_at) finished, MAX(lp.completed_at) last_done
                FROM learning_path_enrollment_item i
                JOIN JSON_TABLE(i.lesson_ids, '$[*]' COLUMNS(lesson_id CHAR(36) PATH '$')) ids ON TRUE
                LEFT JOIN lesson_progress lp ON lp.workspace_id=i.workspace_id AND lp.user_id=i.user_id
                    AND lp.lesson_id=UUID_TO_BIN(ids.lesson_id)
                WHERE i.workspace_id=UUID_TO_BIN(?) AND i.user_id=UUID_TO_BIN(?)
                    AND i.course_id=UUID_TO_BIN(?) AND i.completed_at IS NULL
                GROUP BY i.workspace_id, i.path_id, i.user_id, i.course_id
            ) totals ON p.workspace_id=totals.workspace_id AND p.path_id=totals.path_id
                AND p.user_id=totals.user_id AND p.course_id=totals.course_id
            SET p.done=GREATEST(p.done, totals.finished),
                p.completed_at=IF(totals.finished=JSON_LENGTH(p.lesson_ids), totals.last_done, NULL)
            WHERE p.completed_at IS NULL
            SQL, [(string) $course->getWorkspace()->getId(), (string) $user->getId(), (string) $course->getId()]);
    }

    /** @return array<string,array<string,mixed>> indexed by path UUID */
    public function forLearner(UserEntity $user, ?WorkspaceEntity $workspace = null): array
    {
        $wid = $workspace?->getId() ?? $this->scope->workspaceId();
        if ($wid === null) {
            return [];
        }
        $paths = [];
        $rows = $this->db->iterateAssociative(<<<'SQL'
            SELECT BIN_TO_UUID(e.path_id) pid, e.version_number, e.title, e.description, e.ordered,
                   BIN_TO_UUID(i.course_id) cid, i.title course_title, i.subtitle, i.course_version, i.course_minor,
                   i.duration_ms, JSON_LENGTH(i.lesson_ids) lessons_count, i.done, UNIX_TIMESTAMP(i.completed_at) finished
            FROM learning_path_enrollment e
            JOIN learning_path p ON p.id=e.path_id AND p.workspace_id=e.workspace_id AND p.status='published'
            JOIN learning_path_enrollment_item i ON i.path_id=e.path_id AND i.user_id=e.user_id AND i.workspace_id=e.workspace_id
            WHERE e.workspace_id=UUID_TO_BIN(?) AND e.user_id=UUID_TO_BIN(?)
            ORDER BY e.path_id, i.position
            SQL, [(string) $wid, (string) $user->getId()]);
        foreach ($rows as $row) {
            $paths[$row['pid']] ??= [
                'title' => $row['title'],
                'description' => $row['description'],
                'ordered' => (bool) $row['ordered'],
                'version_number' => (int) $row['version_number'],
                'courses' => [],
            ];
            $paths[$row['pid']]['courses'][] = [
                'id' => $row['cid'],
                'title' => $row['course_title'],
                'subtitle' => $row['subtitle'],
                'enrolled_version' => 'v' . $row['course_version'] . '.' . $row['course_minor'],
                'duration_ms' => (int) $row['duration_ms'],
                'lessons_count' => (int) $row['lessons_count'],
                'done' => (int) $row['done'],
                'completed' => $row['finished'] !== null,
                'completed_at' => $row['finished'] !== null ? (int) $row['finished'] : null,
            ];
        }

        return $paths;
    }
}
