<?php

declare(strict_types=1);

namespace Learning\Application;

use Doctrine\ORM\EntityManagerInterface;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\EnrollmentEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\QuizAttemptEntity;
use Learning\Domain\Entities\QuizAttemptGrantEntity;
use Learning\Domain\Entities\QuizEntity;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\TeamEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Who follows what (lot 6, palier 4, PR 3), for who builds and assigns the courses: one row
 * per person and per course or path begun or assigned, with how far, by when, late or not,
 * and each quiz with its best score and its attempts. Read only: nobody is reached nor told.
 */
class Tracking
{
    public function __construct(
        private EntityManagerInterface $em,
        private Catalogue $catalogue,
        private LearningPaths $paths,
        private Assignments $assignments,
        private Courses $courses,
    ) {
    }

    /**
     * ponytail: the catalogue of each member, read one by one; a query by company if companies reach thousands of people.
     *
     * Of the whole company; or, for a lead (palier 7, PR 4), of the teams they lead: those teams and their members.
     *
     * @param list<TeamEntity>|null $only
     * @return array{people: list<array<string,mixed>>, teams: list<array<string,mixed>>, rows: list<array<string,mixed>>}
     */
    public function report(WorkspaceEntity $workspace, bool $withEmails, ?array $only = null): array
    {
        $teams = [];
        $teamsOf = [];
        foreach ($only ?? $workspace->getTeams() as $team) {
            $teams[] = ['id' => (string) $team->getId(), 'name' => $team->getName()->value];
            foreach ($team->getUsers() as $member) {
                $teamsOf[(string) $member->getId()][] = (string) $team->getId();
            }
        }
        $quizzes = $this->quizStats();
        $finished = $this->finishedAt();

        $people = [];
        $rows = [];
        foreach ($this->members($workspace) as $user) {
            $id = (string) $user->getId();
            if ($only !== null && !isset($teamsOf[$id])) {
                continue;
            }
            $people[] = [
                'id' => $id,
                'name' => trim($user->getFirstName()->value . ' ' . $user->getLastName()->value),
                'email' => $withEmails ? $user->getEmail()?->value : null,
                'teams' => $teamsOf[$id] ?? [],
            ];
            $due = [];
            foreach ($this->assignments->due($user) as $item) {
                $due["{$item['kind']}:{$item['id']}"] = $item;
            }
            foreach ($this->catalogue->all($user) as $course) {
                $given = $due["course:{$course['id']}"] ?? null;
                if (!$course['enrolled'] && $given === null) {
                    continue;
                }
                $rows[] = $this->row($id, 'course', $course, $given, $course['done'], $course['lessons_count']) + [
                    'completed_at' => $finished["$id:{$course['id']}"] ?? null,
                    'quizzes' => $this->quizzesOf($course['id'], $id, $quizzes),
                ];
            }
            foreach ($this->paths->published($user) as $path) {
                $given = $due["path:{$path['id']}"] ?? null;
                if (!$path['started'] && $given === null) {
                    continue;
                }
                // A path is finished the day its last course is (test du palier 4 : the date stayed empty).
                $ends = array_map(static fn(string $course): ?int => $finished["$id:$course"] ?? null, $path['course_ids']);
                $rows[] = $this->row($id, 'path', $path, $given, $path['courses_done'], $path['courses_count']) + [
                    'completed_at' => $path['completed_at'] ?? ($path['completed'] && $ends !== [] ? max($ends) : null),
                    'quizzes' => [],
                ];
            }
        }

        return ['people' => $people, 'teams' => $teams, 'rows' => $rows];
    }

    /**
     * Those late on a mandatory assignment: who, on what, since when, how far.
     *
     * @return list<array<string,mixed>>
     */
    public function late(WorkspaceEntity $workspace, ?string $team = null): array
    {
        $report = $this->report($workspace, true);
        $people = array_column($report['people'], null, 'id');
        $teamId = null;
        foreach ($report['teams'] as $one) {
            if ($team !== null && ($one['id'] === $team || mb_strtolower($one['name']) === mb_strtolower(trim($team)))) {
                $teamId = $one['id'];
            }
        }
        $late = [];
        foreach ($report['rows'] as $row) {
            $person = $people[$row['user']];
            if (!$row['overdue'] || ($team !== null && !in_array($teamId, $person['teams'], true))) {
                continue;
            }
            $late[] = ['person' => $person['name'], 'email' => $person['email'], 'kind' => $row['kind'], 'title' => $row['title'], 'due_on' => $row['due_on'], 'done' => $row['done'], 'total' => $row['total']];
        }

        return $late;
    }

    /**
     * @param array<string,mixed> $item the catalogue row of the course or the path
     * @param array<string,mixed>|null $given what was assigned of it
     * @return array<string,mixed>
     */
    private function row(string $user, string $kind, array $item, ?array $given, int $done, int $total): array
    {
        return [
            'user' => $user,
            'kind' => $kind,
            'id' => $item['id'],
            'title' => $item['title'],
            'assigned' => $given !== null,
            'mandatory' => (bool) ($given['mandatory'] ?? false),
            'due_on' => $given['due_on'] ?? null,
            'overdue' => (bool) ($given['overdue'] ?? false),
            'started' => $item['started'] ?? ($done > 0 || ($item['last_lesson_id'] ?? null) !== null),
            'completed' => (bool) $item['completed'],
            'done' => $done,
            'total' => $total,
        ];
    }

    /**
     * The quiz lessons of a course and where the person stands on each.
     *
     * @param array<string,array{best:?int,used:int,passed:bool,granted:int}> $stats by quiz and person
     * @return list<array<string,mixed>>
     */
    private function quizzesOf(string $courseId, string $user, array $stats): array
    {
        $course = $this->em->find(CourseEntity::class, new Id($courseId));
        if (!$course instanceof CourseEntity) {
            return [];
        }
        $quizzes = [];
        foreach ($this->courses->lessons($course) as $lesson) {
            if ($lesson->getType() !== LessonEntity::QUIZ) {
                continue;
            }
            $quiz = $this->em->getRepository(QuizEntity::class)->findOneBy(['lesson' => $lesson]);
            $mine = $quiz === null ? null : ($stats[(string) $quiz->getId() . ":$user"] ?? null);
            $max = $quiz?->getAttemptsMax();
            $allowed = $max === null ? null : $max + ($mine['granted'] ?? 0);
            $used = $mine['used'] ?? 0;
            $passed = $mine['passed'] ?? false;
            $quizzes[] = [
                'lesson' => (string) $lesson->getId(),
                'title' => $lesson->getTitle(),
                'best_percent' => $mine['best'] ?? null,
                'used' => $used,
                'allowed' => $allowed,
                'passed' => $passed,
                'blocked' => !$passed && $allowed !== null && $used >= $allowed,
            ];
        }

        return $quizzes;
    }

    /**
     * Every attempt of the company, by quiz and person: the best score handed in, how many, passed once, granted.
     *
     * @return array<string,array{best:?int,used:int,passed:bool,granted:int}>
     */
    private function quizStats(): array
    {
        $stats = [];
        foreach ($this->em->getRepository(QuizAttemptEntity::class)->findAll() as $attempt) {
            $key = (string) $attempt->getQuiz()->getId() . ':' . (string) $attempt->getUser()->getId();
            $one = $stats[$key] ?? ['best' => null, 'used' => 0, 'passed' => false, 'granted' => 0];
            $one['used']++;
            if (!$attempt->isOpen()) {
                $one['best'] = max($one['best'] ?? 0, (int) $attempt->getScorePercent());
                $one['passed'] = $one['passed'] || $attempt->isPassed();
            }
            $stats[$key] = $one;
        }
        foreach ($this->em->getRepository(QuizAttemptGrantEntity::class)->findAll() as $grant) {
            $key = (string) $grant->getQuiz()->getId() . ':' . (string) $grant->getUser()->getId();
            $stats[$key] = ($stats[$key] ?? ['best' => null, 'used' => 0, 'passed' => false, 'granted' => 0]);
            $stats[$key]['granted']++;
        }

        return $stats;
    }

    /** @return array<string,int> when each person finished each course, by « person:course » */
    private function finishedAt(): array
    {
        $at = [];
        foreach ($this->em->getRepository(EnrollmentEntity::class)->findAll() as $enrollment) {
            if ($enrollment->getCompletedAt() !== null) {
                $at[(string) $enrollment->getUser()->getId() . ':' . (string) $enrollment->getCourse()->getId()] = $enrollment->getCompletedAt()->getTimestamp();
            }
        }

        return $at;
    }

    /** @return list<UserEntity> the owner and every active member */
    private function members(WorkspaceEntity $workspace): array
    {
        $members = [(string) $workspace->getOwner()->getId() => $workspace->getOwner()];
        foreach ($workspace->getUsers() as $user) {
            $members[(string) $user->getId()] = $user;
        }

        return array_values($members);
    }
}
