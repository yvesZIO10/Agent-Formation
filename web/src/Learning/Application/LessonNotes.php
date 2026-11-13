<?php

declare(strict_types=1);

namespace Learning\Application;

use Doctrine\ORM\EntityManagerInterface;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\LessonNoteEntity;
use InvalidArgumentException;
use User\Domain\Entities\UserEntity;

/**
 * The personal notes of a person in a course (lot 6, palier 2): their own,
 * never another's. The course is reached through the catalogue first.
 */
class LessonNotes
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * The notes of this person in this course, in the order of the course, then of the video.
     *
     * @return list<array<string,mixed>>
     */
    public function of(CourseEntity $course, UserEntity $user): array
    {
        $notes = array_filter(
            $this->em->getRepository(LessonNoteEntity::class)->findBy(['user' => $user], ['createdAt' => 'ASC']),
            static fn(LessonNoteEntity $n): bool => $n->getLesson()->getSection()->getCourse() === $course,
        );
        usort($notes, static fn(LessonNoteEntity $a, LessonNoteEntity $b): int => [
            $a->getLesson()->getSection()->getPosition(), $a->getLesson()->getPosition(), $a->getAtMs() ?? -1,
        ] <=> [
            $b->getLesson()->getSection()->getPosition(), $b->getLesson()->getPosition(), $b->getAtMs() ?? -1,
        ]);

        return array_map($this->view(...), $notes);
    }

    /** @return array<string,mixed> */
    public function add(LessonEntity $lesson, UserEntity $user, mixed $body, mixed $atMs): array
    {
        $note = new LessonNoteEntity($lesson, $user, $this->body($body), is_numeric($atMs) ? (int) $atMs : null);
        $this->em->persist($note);
        $this->em->flush();

        return $this->view($note);
    }

    /** A note of this person in this course, or nothing: another's note is not found. */
    public function find(CourseEntity $course, UserEntity $user, string $id): ?LessonNoteEntity
    {
        $note = $this->em->getRepository(LessonNoteEntity::class)->find($id);

        return $note instanceof LessonNoteEntity && $note->getUser() === $user && $note->getLesson()->getSection()->getCourse() === $course ? $note : null;
    }

    /** @return array<string,mixed> */
    public function rewrite(LessonNoteEntity $note, mixed $body): array
    {
        $note->rewrite($this->body($body));
        $this->em->flush();

        return $this->view($note);
    }

    public function remove(LessonNoteEntity $note): void
    {
        $this->em->remove($note);
        $this->em->flush();
    }

    private function body(mixed $body): string
    {
        $body = is_string($body) ? trim($body) : '';
        if ($body === '') {
            throw new InvalidArgumentException('A note cannot be empty.');
        }
        if (mb_strlen($body) > LessonNoteEntity::BODY_MAX) {
            throw new InvalidArgumentException('This note is too long.');
        }

        return $body;
    }

    /** @return array<string,mixed> */
    private function view(LessonNoteEntity $note): array
    {
        return [
            'id' => (string) $note->getId(),
            'lesson_id' => (string) $note->getLesson()->getId(),
            'body' => $note->getBody(),
            'at_ms' => $note->getAtMs(),
            'created_at' => $note->getCreatedAt()->getTimestamp(),
            'updated_at' => $note->getUpdatedAt()->getTimestamp(),
        ];
    }
}
