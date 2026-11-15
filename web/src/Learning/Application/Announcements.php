<?php

declare(strict_types=1);

namespace Learning\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Events\AnnouncementPostedEvent;
use Psr\EventDispatcher\EventDispatcherInterface;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Notifications\Notifications;
use User\Domain\Entities\UserEntity;

/**
 * The announcements of a course (lot 6, palier 5, PR 1): written by who builds the courses, read by whoever
 * may read the course. A new one goes to everyone enrolled, by the bell and by a short e-mail; an edit tells
 * no one again. No reply under an announcement: questions go to the forum (PR 3).
 */
class Announcements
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
     * The announcements of a course, the latest first.
     *
     * @return list<array<string,mixed>>
     */
    public function of(CourseEntity $course): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT id, author_id, author_name, title, body, created_at, updated_at FROM course_announcement WHERE course_id = ? ORDER BY created_at DESC, id DESC',
            [self::bytes($course)],
            [ParameterType::BINARY],
        );

        return array_map(self::view(...), $rows);
    }

    /**
     * Published at once, then told to everyone enrolled but its author.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function post(CourseEntity $course, UserEntity $author, array $input): array
    {
        [$title, $body] = self::checked($input);
        $id = Uuid::uuid7();
        $now = time();
        $name = trim($author->getFirstName()->value . ' ' . $author->getLastName()->value);
        $this->db->insert('course_announcement', [
            'id' => $id->getBytes(),
            'workspace_id' => $course->getWorkspace()->getId()->getValue()->getBytes(),
            'course_id' => self::bytes($course),
            'author_id' => $author->getId()->getValue()->getBytes(),
            'author_name' => mb_substr($name, 0, 255),
            'title' => $title,
            'body' => $body,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'course_id' => ParameterType::BINARY, 'author_id' => ParameterType::BINARY]);

        $href = "/app/learn/{$course->getId()}";
        $people = $this->db->fetchAllAssociative(
            'SELECT u.id, u.email, u.first_name, u.language FROM enrollment e JOIN user u ON u.id = e.user_id WHERE e.course_id = ? AND e.user_id <> ?',
            [self::bytes($course), $author->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        // ponytail: one e-mail after the other in the request; a queue if a course counts thousands of learners.
        foreach ($people as $person) {
            $this->notifications->notify(Uuid::fromBytes($person['id'])->toString(), (string) $course->getWorkspace()->getId(), 'announcement', $title, $href, $course->getTitle());
            if ($person['email'] !== null) {
                $this->events->dispatch(new AnnouncementPostedEvent((string) $person['email'], (string) $person['first_name'], (string) $person['language'], $name, $course->getTitle(), $title, $href));
            }
        }

        return $this->find($course, $id->toString()) + ['told' => count($people)];
    }

    /** @return array<string,mixed>|null one announcement of this course */
    public function find(CourseEntity $course, string $id): ?array
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $row = $this->db->fetchAssociative(
            'SELECT id, author_id, author_name, title, body, created_at, updated_at FROM course_announcement WHERE course_id = ? AND id = ?',
            [self::bytes($course), Uuid::fromString($id)->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        return $row === false ? null : self::view($row);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function edit(CourseEntity $course, string $id, array $input): array
    {
        $current = $this->find($course, $id) ?? throw new InvalidArgumentException('This announcement does not exist.');
        [$title, $body] = self::checked($input + ['title' => $current['title'], 'body' => $current['body']]);
        $this->db->update(
            'course_announcement',
            ['title' => $title, 'body' => $body, 'updated_at' => time()],
            ['id' => Uuid::fromString($id)->getBytes()],
            ['id' => ParameterType::BINARY],
        );

        return (array) $this->find($course, $id);
    }

    public function remove(CourseEntity $course, string $id): void
    {
        $this->db->delete('course_announcement', ['course_id' => self::bytes($course), 'id' => Uuid::fromString($id)->getBytes()], ['course_id' => ParameterType::BINARY, 'id' => ParameterType::BINARY]);
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0: string, 1: string}
     */
    private static function checked(array $input): array
    {
        $title = is_string($input['title'] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $input['title'])) : '';
        $body = is_string($input['body'] ?? null) ? trim($input['body']) : '';
        if ($title === '' || mb_strlen($title) > self::TITLE_MAX) {
            throw new InvalidArgumentException('Give the announcement a title, ' . self::TITLE_MAX . ' characters at most.');
        }
        if ($body === '' || mb_strlen($body) > self::BODY_MAX) {
            throw new InvalidArgumentException('Write the announcement, ' . self::BODY_MAX . ' characters at most.');
        }

        return [$title, $body];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function view(array $row): array
    {
        return [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'author_id' => $row['author_id'] === null ? null : Uuid::fromBytes($row['author_id'])->toString(),
            'author' => $row['author_name'],
            'title' => $row['title'],
            'body' => $row['body'],
            'created_at' => (int) $row['created_at'],
            'updated_at' => (int) $row['updated_at'],
        ];
    }

    private static function bytes(CourseEntity $course): string
    {
        return $course->getId()->getValue()->getBytes();
    }
}
