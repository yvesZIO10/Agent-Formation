<?php

declare(strict_types=1);

namespace Learning\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Events\AnswerAcceptedEvent;
use Psr\EventDispatcher\EventDispatcherInterface;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Notifications\Notifications;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The questions of a course (lot 6, palier 5, PR 3), decided on 15/11: whoever follows the course asks, on a
 * lesson and at the second of its video if they wish; anyone enrolled answers, and so does who builds the
 * courses. The answer kept is marked by the author of the question or by who builds the courses.
 * The bell: the author of the question at each answer, who built the course and the admins at each question.
 * The e-mail: only for an answer kept. A message hidden by the moderation (PR 4) is shown no more.
 */
class Questions
{
    public const TITLE_MAX = 200;
    public const BODY_MAX = 10000;

    public function __construct(
        private Connection $db,
        private Notifications $notifications,
        private EventDispatcherInterface $events,
    ) {
    }

    /**
     * The questions of a course, the latest first; of one lesson, or matching words, if asked.
     *
     * @return list<array<string,mixed>>
     */
    public function of(CourseEntity $course, UserEntity $viewer, ?string $lesson = null, ?string $search = null): array
    {
        // A question hidden by the moderation is shown to its author alone.
        $where = 'q.course_id = ? AND (q.hidden_at IS NULL OR q.user_id = ?)';
        $params = [self::bytes($course), $viewer->getId()->getValue()->getBytes()];
        $types = [ParameterType::BINARY, ParameterType::BINARY];
        if ($lesson !== null && Uuid::isValid($lesson)) {
            $where .= ' AND q.lesson_id = ?';
            $params[] = Uuid::fromString($lesson)->getBytes();
            $types[] = ParameterType::BINARY;
        }
        $search = trim((string) $search);
        if ($search !== '') {
            $like = '%' . addcslashes(mb_substr($search, 0, 100), '%_\\') . '%';
            $where .= ' AND (q.title LIKE ? OR q.body LIKE ? OR EXISTS (SELECT 1 FROM course_answer s WHERE s.question_id = q.id AND s.hidden_at IS NULL AND s.body LIKE ?))';
            array_push($params, $like, $like, $like);
            array_push($types, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING);
        }

        return array_map(fn(array $row): array => $this->summary($row, $viewer), $this->db->fetchAllAssociative(
            self::SUMMARY . " WHERE {$where} ORDER BY q.created_at DESC, q.id DESC LIMIT 200",
            $params,
            $types,
        ));
    }

    /**
     * Those with no answer kept yet in the company, the oldest first: what is left to answer.
     *
     * @return list<array<string,mixed>>
     */
    public function open(WorkspaceEntity $workspace, UserEntity $viewer): array
    {
        return array_map(fn(array $row): array => $this->summary($row, $viewer), $this->db->fetchAllAssociative(
            self::SUMMARY . ' WHERE q.workspace_id = ? AND q.accepted_answer_id IS NULL AND q.hidden_at IS NULL ORDER BY q.created_at ASC, q.id ASC LIMIT 200',
            [$workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        ));
    }

    /**
     * One question, its text and its answers, the one kept first, then in their order.
     *
     * @return array<string,mixed>|null
     */
    public function thread(CourseEntity $course, string $id, UserEntity $viewer, bool $builds): ?array
    {
        $row = Uuid::isValid($id) ? $this->db->fetchAssociative(
            self::SUMMARY . ' WHERE q.course_id = ? AND q.id = ? AND (q.hidden_at IS NULL OR q.user_id = ?)',
            [self::bytes($course), Uuid::fromString($id)->getBytes(), $viewer->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY],
        ) : false;
        if ($row === false) {
            return null;
        }
        $question = $this->summary($row, $viewer);
        $me = $viewer->getId()->getValue()->getBytes();
        $answers = array_map(fn(array $a): array => [
            'id' => Uuid::fromBytes($a['id'])->toString(),
            'body' => $a['body'],
            'author' => Reviews::signature((string) $a['first_name'], (string) $a['last_name']),
            'staff' => self::staff($a),
            'mine' => $a['user_id'] === $me,
            'can_delete' => $builds || $a['user_id'] === $me,
            'hidden' => $a['hidden_at'] !== null,
            'accepted' => $a['id'] === $row['accepted_answer_id'],
            'created_at' => (int) $a['created_at'],
        ], $this->db->fetchAllAssociative(
            "SELECT a.id, a.user_id, a.body, a.hidden_at, a.created_at, u.first_name, u.last_name, m.role, w.owner_id = a.user_id AS owner
             FROM course_answer a JOIN user u ON u.id = a.user_id JOIN workspace w ON w.id = a.workspace_id
             LEFT JOIN workspace_membership m ON m.workspace_id = a.workspace_id AND m.user_id = a.user_id AND m.status = 'active'
             WHERE a.question_id = ? AND (a.hidden_at IS NULL OR a.user_id = ?) ORDER BY a.created_at ASC, a.id ASC",
            [$row['id'], $me],
            [ParameterType::BINARY, ParameterType::BINARY],
        ));
        usort($answers, static fn(array $a, array $b): int => $b['accepted'] <=> $a['accepted']);

        return array_merge($question, [
            'body' => $row['body'],
            'answers' => $answers,
            'can_accept' => $builds || $question['mine'],
            'can_delete' => $builds || $question['mine'],
        ]);
    }

    /**
     * Asked at once; who built the course and the admins are told by the bell.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function ask(CourseEntity $course, UserEntity $user, array $input): array
    {
        $title = is_string($input['title'] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $input['title'])) : '';
        if ($title === '' || mb_strlen($title) > self::TITLE_MAX) {
            throw new InvalidArgumentException('Give the question a title, ' . self::TITLE_MAX . ' characters at most.');
        }
        $body = self::text($input['body'] ?? null);
        $lesson = null;
        if (is_string($input['lesson'] ?? null) && Uuid::isValid($input['lesson'])) {
            $lesson = $this->db->fetchOne(
                'SELECT l.id FROM lesson l JOIN course_section s ON s.id = l.course_section_id WHERE s.course_id = ? AND l.id = ?',
                [self::bytes($course), Uuid::fromString($input['lesson'])->getBytes()],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            if ($lesson === false) {
                throw new InvalidArgumentException('This lesson is not in the course.');
            }
        }
        $at = $input['at_ms'] ?? null;
        $at = $lesson !== null && is_int($at) && $at >= 0 ? $at : null;
        $id = Uuid::uuid7();
        $now = time();
        $this->db->insert('course_question', [
            'id' => $id->getBytes(),
            'workspace_id' => self::workspace($course),
            'course_id' => self::bytes($course),
            'lesson_id' => $lesson,
            'at_ms' => $at,
            'user_id' => $user->getId()->getValue()->getBytes(),
            'title' => $title,
            'body' => $body,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'course_id' => ParameterType::BINARY, 'lesson_id' => ParameterType::BINARY, 'user_id' => ParameterType::BINARY]);

        $me = $user->getId()->getValue()->getBytes();
        foreach (array_diff(self::team($this->db, $course), [$me]) as $person) {
            $this->notifications->notify(Uuid::fromBytes($person)->toString(), (string) $course->getWorkspace()->getId(), 'question', $title, "/app/questions?course={$course->getId()}&question={$id}", $course->getTitle());
        }

        return (array) $this->thread($course, $id->toString(), $user, false);
    }

    /** Given under the question; its author is told by the bell. */
    public function answer(CourseEntity $course, string $id, UserEntity $user, mixed $text): void
    {
        $question = $this->question($course, $id);
        $body = self::text($text) ?? throw new InvalidArgumentException('Write the answer.');
        $now = time();
        $this->db->insert('course_answer', [
            'id' => Uuid::uuid7()->getBytes(),
            'workspace_id' => self::workspace($course),
            'question_id' => $question['id'],
            'user_id' => $user->getId()->getValue()->getBytes(),
            'body' => $body,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'question_id' => ParameterType::BINARY, 'user_id' => ParameterType::BINARY]);
        $this->db->update('course_question', ['updated_at' => $now], ['id' => $question['id']], ['id' => ParameterType::BINARY]);
        if ($question['user_id'] !== $user->getId()->getValue()->getBytes()) {
            $this->notifications->notify(Uuid::fromBytes($question['user_id'])->toString(), (string) $course->getWorkspace()->getId(), 'question_answer', $question['title'], self::link($course, $question), self::name($user));
        }
    }

    /**
     * The answer kept, or none again. Its author and the author of the question are told, the latter by e-mail too.
     *
     * @throws QuestionRefused when the person is neither the author of the question nor builds the courses
     */
    public function accept(CourseEntity $course, string $id, mixed $answer, UserEntity $user, bool $builds): void
    {
        $question = $this->question($course, $id);
        $me = $user->getId()->getValue()->getBytes();
        if (!$builds && $question['user_id'] !== $me) {
            throw new QuestionRefused();
        }
        $kept = null;
        if ($answer !== null) {
            $kept = is_string($answer) && Uuid::isValid($answer) ? $this->db->fetchAssociative(
                'SELECT id, user_id FROM course_answer WHERE question_id = ? AND id = ? AND hidden_at IS NULL',
                [$question['id'], Uuid::fromString($answer)->getBytes()],
                [ParameterType::BINARY, ParameterType::BINARY],
            ) : false;
            if ($kept === false) {
                throw new InvalidArgumentException('This answer does not exist.');
            }
        }
        $this->db->update('course_question', ['accepted_answer_id' => $kept['id'] ?? null], ['id' => $question['id']], ['id' => ParameterType::BINARY]);
        if ($kept === null || $kept['id'] === $question['accepted_answer_id']) {
            return;
        }
        $workspace = (string) $course->getWorkspace()->getId();
        $href = self::link($course, $question);
        if ($kept['user_id'] !== $me) {
            $this->notifications->notify(Uuid::fromBytes($kept['user_id'])->toString(), $workspace, 'answer_accepted', $question['title'], $href, $course->getTitle());
        }
        if ($question['user_id'] !== $me) {
            $this->notifications->notify(Uuid::fromBytes($question['user_id'])->toString(), $workspace, 'question_solved', $question['title'], $href, self::name($user));
            $author = $this->db->fetchAssociative('SELECT email, first_name, language FROM user WHERE id = ?', [$question['user_id']], [ParameterType::BINARY]);
            if ($author !== false && $author['email'] !== null) {
                $this->events->dispatch(new AnswerAcceptedEvent((string) $author['email'], (string) $author['first_name'], (string) $author['language'], $course->getTitle(), $question['title'], $href));
            }
        }
    }

    /**
     * Permanently deletes a question and its answers (allowed for its author or training team/admins).
     *
     * @throws QuestionRefused when the person is neither the author nor builds the courses
     */
    public function deleteQuestion(CourseEntity $course, string $id, UserEntity $user, bool $builds): void
    {
        $row = Uuid::isValid($id) ? $this->db->fetchAssociative(
            'SELECT id, user_id FROM course_question WHERE course_id = ? AND id = ?',
            [self::bytes($course), Uuid::fromString($id)->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        ) : false;
        if ($row === false) {
            throw new InvalidArgumentException('This question does not exist.');
        }
        $me = $user->getId()->getValue()->getBytes();
        if (!$builds && $row['user_id'] !== $me) {
            throw new QuestionRefused('Only the author or the training team can delete this question.');
        }
        $answerIds = $this->db->fetchFirstColumn(
            'SELECT id FROM course_answer WHERE question_id = ?',
            [$row['id']],
            [ParameterType::BINARY],
        );
        foreach ($answerIds as $ansBytes) {
            $this->db->executeStatement(
                "DELETE FROM content_report WHERE kind = 'answer' AND item_id = ?",
                [$ansBytes],
                [ParameterType::BINARY],
            );
        }
        $this->db->executeStatement(
            "DELETE FROM content_report WHERE kind = 'question' AND item_id = ?",
            [$row['id']],
            [ParameterType::BINARY],
        );
        $this->db->executeStatement(
            'DELETE FROM course_question WHERE id = ? AND course_id = ?',
            [$row['id'], self::bytes($course)],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
    }

    /**
     * Permanently deletes a single answer (allowed for its author or training team/admins).
     *
     * @throws QuestionRefused when the person is neither the author nor builds the courses
     */
    public function deleteAnswer(CourseEntity $course, string $questionId, string $answerId, UserEntity $user, bool $builds): void
    {
        if (!Uuid::isValid($questionId) || !Uuid::isValid($answerId)) {
            throw new InvalidArgumentException('This answer does not exist.');
        }
        $qBytes = Uuid::fromString($questionId)->getBytes();
        $aBytes = Uuid::fromString($answerId)->getBytes();
        $row = $this->db->fetchAssociative(
            'SELECT a.id, a.user_id, q.accepted_answer_id
             FROM course_answer a
             JOIN course_question q ON q.id = a.question_id
             WHERE q.course_id = ? AND q.id = ? AND a.id = ?',
            [self::bytes($course), $qBytes, $aBytes],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY],
        );
        if ($row === false) {
            throw new InvalidArgumentException('This answer does not exist.');
        }
        $me = $user->getId()->getValue()->getBytes();
        if (!$builds && $row['user_id'] !== $me) {
            throw new QuestionRefused('Only the author or the training team can delete this answer.');
        }
        if ($row['accepted_answer_id'] === $aBytes) {
            $this->db->update('course_question', ['accepted_answer_id' => null], ['id' => $qBytes], ['id' => ParameterType::BINARY]);
        }
        $this->db->executeStatement(
            "DELETE FROM content_report WHERE kind = 'answer' AND item_id = ?",
            [$aBytes],
            [ParameterType::BINARY],
        );
        $this->db->executeStatement(
            'DELETE FROM course_answer WHERE id = ? AND question_id = ?',
            [$aBytes, $qBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
    }

    /**
     * Who is told of what the learners write: who built the course, the admins and the owner.
     *
     * @return list<string> their ids, as bytes
     */
    public static function team(Connection $db, CourseEntity $course): array
    {
        $workspace = self::workspace($course);
        $people = $db->fetchFirstColumn(
            "SELECT m.user_id FROM workspace_membership m WHERE m.workspace_id = ? AND m.role = 'admin' AND m.status = 'active'
             UNION SELECT w.owner_id FROM workspace w WHERE w.id = ? AND w.owner_id IS NOT NULL",
            [$workspace, $workspace],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if ($course->getCreatedBy() !== null) {
            $people[] = $course->getCreatedBy()->getId()->getValue()->getBytes();
        }

        return array_values(array_unique(array_filter($people, 'is_string')));
    }

    /** Enrolled in the course: who may ask and answer from the catalogue. */
    public function follows(CourseEntity $course, UserEntity $user): bool
    {
        return $this->db->fetchOne(
            'SELECT 1 FROM enrollment WHERE course_id = ? AND user_id = ?',
            [self::bytes($course), $user->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        ) !== false;
    }

    private const SUMMARY = 'SELECT q.id, q.course_id, q.lesson_id, q.at_ms, q.user_id, q.title, q.body, q.accepted_answer_id, q.hidden_at, q.created_at, q.updated_at,
        u.first_name, u.last_name, c.title AS course_title, l.title AS lesson_title,
        (SELECT COUNT(*) FROM course_answer a WHERE a.question_id = q.id AND a.hidden_at IS NULL) AS answers
        FROM course_question q JOIN user u ON u.id = q.user_id JOIN course c ON c.id = q.course_id LEFT JOIN lesson l ON l.id = q.lesson_id';

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function summary(array $row, UserEntity $viewer): array
    {
        return [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'course' => ['id' => Uuid::fromBytes($row['course_id'])->toString(), 'title' => $row['course_title']],
            'lesson' => $row['lesson_id'] === null ? null : ['id' => Uuid::fromBytes($row['lesson_id'])->toString(), 'title' => $row['lesson_title']],
            'at_ms' => $row['at_ms'] === null ? null : (int) $row['at_ms'],
            'title' => $row['title'],
            'excerpt' => $row['body'] === null ? null : mb_substr(trim((string) preg_replace('/[#*_`>\[\]()!-]+|\s+/u', ' ', $row['body'])), 0, 160),
            'author' => Reviews::signature((string) $row['first_name'], (string) $row['last_name']),
            'mine' => $row['user_id'] === $viewer->getId()->getValue()->getBytes(),
            'answers' => (int) $row['answers'],
            'solved' => $row['accepted_answer_id'] !== null,
            'hidden' => $row['hidden_at'] !== null,
            'created_at' => (int) $row['created_at'],
            'updated_at' => (int) $row['updated_at'],
        ];
    }

    /** @return array<string,mixed> */
    private function question(CourseEntity $course, string $id): array
    {
        $row = Uuid::isValid($id) ? $this->db->fetchAssociative(
            'SELECT id, user_id, title, lesson_id, at_ms, accepted_answer_id FROM course_question WHERE course_id = ? AND id = ? AND hidden_at IS NULL',
            [self::bytes($course), Uuid::fromString($id)->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        ) : false;

        return $row === false ? throw new InvalidArgumentException('This question does not exist.') : $row;
    }

    /**
     * The lesson, at its second, with the question open.
     *
     * @param array<string,mixed> $question
     */
    private static function link(CourseEntity $course, array $question): string
    {
        $query = ['question' => Uuid::fromBytes($question['id'])->toString()];
        if ($question['lesson_id'] !== null) {
            $query = ['lesson' => Uuid::fromBytes($question['lesson_id'])->toString()] + ($question['at_ms'] === null ? [] : ['at' => (int) $question['at_ms']]) + $query;
        }

        return "/app/learn/{$course->getId()}?" . http_build_query($query);
    }

    /** @param array<string,mixed> $row who builds the courses: the owner, an admin, a creator */
    private static function staff(array $row): bool
    {
        return (bool) $row['owner'] || in_array($row['role'], ['admin', 'creator'], true);
    }

    private static function name(UserEntity $user): string
    {
        return Reviews::signature($user->getFirstName()->value, $user->getLastName()->value);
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

    private static function workspace(CourseEntity $course): string
    {
        return $course->getWorkspace()->getId()->getValue()->getBytes();
    }
}
