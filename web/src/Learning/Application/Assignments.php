<?php

declare(strict_types=1);

namespace Learning\Application;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Domain\Entities\AssignmentEntity;
use Learning\Domain\Entities\AssignmentNoticeEntity;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LearningPathEntity;
use Learning\Domain\Events\AssignmentReceivedEvent;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Notifications\Notifications;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\TeamEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Courses and paths given to follow (lot 6, palier 4, PR 2). Who has an
 * assignment is read when asked: a team's follows its members, the whole
 * company's every member. A person it reaches is enrolled and told once, by
 * the bell and an e-mail: when it is made, when they join the team, and at
 * the latest when they open their courses.
 */
class Assignments
{
    public function __construct(
        private EntityManagerInterface $em,
        private Courses $courses,
        private LearningPaths $paths,
        private PathEnrollments $pathEnrollments,
        private Catalogue $catalogue,
        private Notifications $notifications,
        private EventDispatcherInterface $events,
    ) {
    }

    /**
     * Every assignment of the company, the latest first, for who assigns.
     *
     * @return list<array<string,mixed>>
     */
    /**
     * Every assignment of the company; or, for a lead (palier 7, PR 4), those aimed at their teams or their members.
     *
     * @param list<TeamEntity>|null $teams
     * @return list<array<string,mixed>>
     */
    public function all(?array $teams = null, bool $withEmails = false): array
    {
        return array_values(array_map(
            fn(AssignmentEntity $a): array => $this->view($a, $withEmails),
            array_filter($this->assignments(), fn(AssignmentEntity $a): bool => $this->within($a, $teams)),
        ));
    }

    /**
     * Whether a lead reaches this assignment: aimed at one of their teams, or at a member of one; never the whole
     * company. Anyone who follows the whole company (null) reaches all.
     *
     * @param list<TeamEntity>|null $teams
     */
    public function within(AssignmentEntity $assignment, ?array $teams): bool
    {
        if ($teams === null) {
            return true;
        }
        $team = $assignment->getTeam();
        $user = $assignment->getUser();

        return match ($assignment->getTarget()) {
            AssignmentEntity::TEAM => $team !== null && in_array($team, $teams, true),
            AssignmentEntity::PERSON => $user !== null && array_filter($teams, fn(TeamEntity $t): bool => $this->inTeam($t, $user)) !== [],
            default => false,
        };
    }

    /**
     * What can be assigned, and to whom: the courses and paths published; the teams and the people, all of them,
     * or those of the teams a lead leads. The e-mails, to who manages the members only.
     *
     * @param list<TeamEntity>|null $teams
     * @return array{items: list<array<string,string>>, teams: list<array<string,string>>, people: list<array<string,?string>>}
     */
    public function choices(WorkspaceEntity $workspace, ?array $teams, bool $withEmails): array
    {
        $items = [];
        foreach ($this->paths->all() as $path) {
            if ($path['status'] === CourseEntity::PUBLISHED) {
                $items[] = ['kind' => 'path', 'id' => $path['id'], 'title' => $path['title']];
            }
        }
        foreach ($this->em->getRepository(CourseEntity::class)->findBy(['workspace' => $workspace, 'status' => CourseEntity::PUBLISHED], ['title' => 'ASC']) as $course) {
            $items[] = ['kind' => 'course', 'id' => (string) $course->getId(), 'title' => $course->getTitle()];
        }
        $people = [];
        foreach ($this->members($workspace) as $user) {
            if ($teams === null || array_filter($teams, fn(TeamEntity $t): bool => $this->inTeam($t, $user)) !== []) {
                $people[] = ['id' => (string) $user->getId(), 'name' => $this->nameOf($user), 'email' => $withEmails ? $user->getEmail()?->value : null];
            }
        }

        return [
            'items' => $items,
            'teams' => array_map(static fn(TeamEntity $t): array => ['id' => (string) $t->getId(), 'name' => $t->getName()->value], $teams ?? iterator_to_array($workspace->getTeams(), false)),
            'people' => $people,
        ];
    }

    public function find(mixed $id, WorkspaceEntity $workspace): ?AssignmentEntity
    {
        return $this->courses->find(AssignmentEntity::class, $id, $workspace);
    }

    /**
     * A new assignment: a published course or path, to a person (an id or an e-mail), a team (an id
     * or a name) or the whole company; mandatory with a due date, or advised. Its people are reached at once.
     *
     * A lead assigns to one of their teams or one of its members only (palier 7, PR 4).
     *
     * @param array<string,mixed> $input
     * @param list<TeamEntity>|null $teams
     * @return array<string,mixed>
     */
    public function create(WorkspaceEntity $workspace, UserEntity $by, array $input, ?array $teams = null, bool $withEmails = false): array
    {
        $item = $this->itemOf($workspace, $input);
        $to = match ($input['target'] ?? null) {
            AssignmentEntity::PERSON => $this->personOf($workspace, $input['user'] ?? null),
            AssignmentEntity::TEAM => $this->teamOf($workspace, $input['team'] ?? null),
            AssignmentEntity::COMPANY => null,
            default => throw new InvalidArgumentException('Assign to a person, a team or the whole company.'),
        };
        [$dueOn, $mandatory] = $this->planOf($input);
        if ($teams !== null && ($to === null || ($to instanceof TeamEntity ? !in_array($to, $teams, true) : array_filter($teams, fn(TeamEntity $t): bool => $this->inTeam($t, $to)) === []))) {
            throw new InvalidArgumentException('Assign to one of your teams or one of its members.');
        }
        foreach ($this->assignments() as $one) {
            if ($one->getItem() === $item && $one->getTarget() === ($input['target'] ?? null) && ($one->getUser() ?? $one->getTeam()) === $to) {
                throw new InvalidArgumentException('This is already assigned to them: change its due date instead.');
            }
        }

        $assignment = new AssignmentEntity($workspace, $by, $item, $to, $dueOn, $mandatory);
        $this->em->persist($assignment);
        $this->em->flush();
        foreach ($this->recipients($assignment) as $user) {
            $this->tell($assignment, $user);
        }

        return $this->view($assignment, $withEmails);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function edit(AssignmentEntity $assignment, array $input, bool $withEmails = false): array
    {
        [$dueOn, $mandatory] = $this->planOf($input + ['due_on' => $assignment->getDueOn()?->format('Y-m-d'), 'mandatory' => $assignment->isMandatory()]);
        $assignment->plan($dueOn, $mandatory);
        $this->em->flush();

        return $this->view($assignment, $withEmails);
    }

    /** Withdrawn: it leaves « To do »; what was learnt stays. */
    public function remove(AssignmentEntity $assignment): void
    {
        $this->em->remove($assignment);
        $this->em->flush();
    }

    /** Everyone it reaches now and was not told yet: enrolled, and told. */
    public function reach(UserEntity $user, WorkspaceEntity $workspace): void
    {
        $told = [];
        foreach ($this->em->getRepository(AssignmentNoticeEntity::class)->findBy(['user' => $user]) as $notice) {
            $told[(string) $notice->getAssignment()->getId()] = true;
        }
        foreach ($this->assignments() as $assignment) {
            if (!isset($told[(string) $assignment->getId()]) && $assignment->getWorkspace() === $workspace && $this->reaches($assignment, $user)) {
                $this->tell($assignment, $user);
            }
        }
    }

    /**
     * What this person has to follow: each course or path once, with the nearest due date and mandatory
     * if one of its assignments is; the unfinished first, the nearest due first.
     *
     * @return list<array<string,mixed>>
     */
    public function mine(UserEntity $user, WorkspaceEntity $workspace): array
    {
        $this->reach($user, $workspace);

        return $this->due($user);
    }

    /**
     * The same, read only: nobody reached nor told, for who follows the person.
     *
     * @return list<array<string,mixed>>
     */
    public function due(UserEntity $user): array
    {
        $courses = array_column($this->catalogue->all($user), null, 'id');
        $paths = array_column($this->paths->published($user), null, 'id');
        $today = (new DateTimeImmutable())->format('Y-m-d');

        $mine = [];
        foreach ($this->assignments() as $assignment) {
            if (!$this->reaches($assignment, $user)) {
                continue;
            }
            $item = $assignment->getItem();
            $kind = $item instanceof CourseEntity ? 'course' : 'path';
            $row = ($kind === 'course' ? $courses : $paths)[(string) $item->getId()] ?? null;
            if ($row === null) {
                // Withdrawn since: nothing to follow.
                continue;
            }
            $key = "$kind:{$row['id']}";
            $due = $assignment->getDueOn()?->format('Y-m-d');
            $before = $mine[$key] ?? null;
            $mine[$key] = [
                'kind' => $kind,
                'id' => $row['id'],
                'title' => $row['title'],
                'poster_url' => $row['poster_url'] ?? null,
                'due_on' => ($days = array_filter([$before['due_on'] ?? null, $due])) === [] ? null : min($days),
                'mandatory' => ($before['mandatory'] ?? false) || $assignment->isMandatory(),
                'completed' => (bool) $row['completed'],
                $kind => $row,
            ];
        }
        $mine = array_map(static fn(array $one): array => $one + [
            'overdue' => $one['mandatory'] && $one['due_on'] !== null && !$one['completed'] && $one['due_on'] < $today,
        ], array_values($mine));
        usort($mine, static fn(array $a, array $b): int => [$a['completed'], $a['due_on'] ?? '9999', $a['title']] <=> [$b['completed'], $b['due_on'] ?? '9999', $b['title']]);

        return $mine;
    }

    /** @return array<string,mixed> */
    public function view(AssignmentEntity $assignment, bool $withEmails = false): array
    {
        $item = $assignment->getItem();
        $user = $assignment->getUser();
        $team = $assignment->getTeam();

        return [
            'id' => (string) $assignment->getId(),
            'item' => [
                'kind' => $item instanceof CourseEntity ? 'course' : 'path',
                'id' => (string) $item->getId(),
                'title' => $item->getTitle(),
                'status' => $item->getStatus(),
            ],
            'target' => $assignment->getTarget(),
            'user' => $user === null ? null : ['id' => (string) $user->getId(), 'name' => $this->nameOf($user), 'email' => $withEmails ? $user->getEmail()?->value : null],
            'team' => $team === null ? null : ['id' => (string) $team->getId(), 'name' => $team->getName()->value],
            'due_on' => $assignment->getDueOn()?->format('Y-m-d'),
            'mandatory' => $assignment->isMandatory(),
            'people' => count($this->recipients($assignment)),
            'assigned_by' => $assignment->getAssignedBy() === null ? null : $this->nameOf($assignment->getAssignedBy()),
            'created_at' => $assignment->getCreatedAt()->getTimestamp(),
        ];
    }

    /**
     * The people an assignment reaches today.
     *
     * @return list<UserEntity>
     */
    private function recipients(AssignmentEntity $assignment): array
    {
        $workspace = $assignment->getWorkspace();

        return array_values(array_filter(
            $this->members($workspace),
            fn(UserEntity $user): bool => $this->reaches($assignment, $user),
        ));
    }

    private function reaches(AssignmentEntity $assignment, UserEntity $user): bool
    {
        return match ($assignment->getTarget()) {
            AssignmentEntity::PERSON => $assignment->getUser()?->getId()->equals($user->getId()) ?? false,
            AssignmentEntity::TEAM => $assignment->getTeam() !== null && $this->inTeam($assignment->getTeam(), $user),
            default => $assignment->getWorkspace()->hasUser($user),
        };
    }

    private function inTeam(TeamEntity $team, UserEntity $user): bool
    {
        foreach ($team->getUsers() as $member) {
            if ($member->getId()->equals($user->getId())) {
                return true;
            }
        }

        return false;
    }

    /** Enrolled in what it holds, and told once: the bell, then an e-mail. */
    private function tell(AssignmentEntity $assignment, UserEntity $user): void
    {
        $item = $assignment->getItem();
        if ($item instanceof LearningPathEntity) {
            $this->pathEnrollments->assign($item, $user);
            $edition = $this->pathEnrollments->forLearner($user, $item->getWorkspace())[(string) $item->getId()] ?? null;
            $courses = [];
            foreach ($edition['courses'] ?? [] as $required) {
                $course = $this->courses->find(CourseEntity::class, $required['id'], $item->getWorkspace());
                if ($course instanceof CourseEntity) {
                    $courses[] = $course;
                }
            }
        } else {
            $courses = [$item];
        }
        foreach ($courses as $course) {
            if ($course->getStatus() !== CourseEntity::PUBLISHED) {
                continue;
            }
            try {
                $this->catalogue->enroll($course, $user);
            } catch (LessonLocked) {
                // Waiting in an ordered path: the learner begins it once the one before is finished.
            }
        }
        $this->em->persist(new AssignmentNoticeEntity($assignment, $user));
        $this->em->flush();

        $href = $item instanceof CourseEntity ? "/app/learn/{$item->getId()}" : "/app/learn/paths/{$item->getId()}";
        $due = $assignment->getDueOn();
        // The bell says it in the language of whoever reads it: the kind, the title, the due date.
        $this->notifications->notify((string) $user->getId(), (string) $assignment->getWorkspace()->getId(), 'assignment', $item->getTitle(), $href, $due?->format('Y-m-d'));
        $this->events->dispatch(new AssignmentReceivedEvent($assignment, $user));
    }

    /**
     * The course or the path, published, of this company.
     *
     * @param array<string,mixed> $input
     */
    private function itemOf(WorkspaceEntity $workspace, array $input): CourseEntity|LearningPathEntity
    {
        $item = isset($input['course'])
            ? $this->courses->find(CourseEntity::class, $input['course'], $workspace)
            : (isset($input['path']) ? $this->paths->find($input['path'], $workspace) : null);
        if ($item === null) {
            throw new InvalidArgumentException('Choose a course or a path of the company to assign.');
        }
        if ($item->getStatus() !== CourseEntity::PUBLISHED) {
            throw new InvalidArgumentException('Only a published course or path is assigned: publish it first.');
        }

        return $item;
    }

    private function personOf(WorkspaceEntity $workspace, mixed $who): UserEntity
    {
        foreach ($this->members($workspace) as $user) {
            if (is_string($who) && ((string) $user->getId() === $who || strcasecmp((string) $user->getEmail()?->value, trim($who)) === 0)) {
                return $user;
            }
        }

        throw new InvalidArgumentException('This person is not a member of the company.');
    }

    private function teamOf(WorkspaceEntity $workspace, mixed $which): TeamEntity
    {
        foreach ($workspace->getTeams() as $team) {
            if (is_string($which) && ((string) $team->getId() === $which || mb_strtolower($team->getName()->value) === mb_strtolower(trim($which)))) {
                return $team;
            }
        }

        throw new InvalidArgumentException('This team does not exist in the company.');
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0: ?DateTimeInterface, 1: bool}
     */
    private function planOf(array $input): array
    {
        $mandatory = $input['mandatory'] ?? false;
        if (!is_bool($mandatory)) {
            throw new InvalidArgumentException('Say whether it is mandatory or advised.');
        }
        $raw = $input['due_on'] ?? null;
        $dueOn = null;
        if ($raw !== null && $raw !== '') {
            $dueOn = is_string($raw) ? DateTimeImmutable::createFromFormat('!Y-m-d', $raw) : false;
            if ($dueOn === false || $dueOn->format('Y-m-d') !== $raw) {
                throw new InvalidArgumentException('The due date is a day, as 2026-12-31.');
            }
            if ($raw < (new DateTimeImmutable())->format('Y-m-d')) {
                throw new InvalidArgumentException('The due date is already past.');
            }
        }
        if ($mandatory && $dueOn === null) {
            throw new InvalidArgumentException('A mandatory assignment needs a due date.');
        }

        return [$dueOn, $mandatory];
    }

    /**
     * The owner and every active member.
     *
     * @return list<UserEntity>
     */
    public function members(WorkspaceEntity $workspace): array
    {
        $members = [(string) $workspace->getOwner()->getId() => $workspace->getOwner()];
        foreach ($workspace->getUsers() as $user) {
            $members[(string) $user->getId()] = $user;
        }

        return array_values($members);
    }

    private function nameOf(UserEntity $user): string
    {
        return trim($user->getFirstName()->value . ' ' . $user->getLastName()->value);
    }

    /** @return list<AssignmentEntity> */
    private function assignments(): array
    {
        return $this->em->getRepository(AssignmentEntity::class)->findBy([], ['createdAt' => 'DESC', 'id.value' => 'DESC']);
    }
}
