<?php

declare(strict_types=1);

namespace Learning\Application;

use Agent\Domain\Entities\MediaAssetEntity;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\CourseFileEntity;
use Learning\Domain\Entities\EnrollmentEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\LessonResourceEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The side of the person who learns (lot 6, palier 2). A course is read when
 * it is published, or archived and begun; a draft never. What its lessons
 * show is read under the same rule, and nothing else of the company.
 */
class Catalogue
{
    public function __construct(
        private EntityManagerInterface $em,
        private Courses $courses,
    ) {
    }

    /**
     * The published courses of the company, and the archived ones this person began.
     *
     * @return list<array<string,mixed>>
     */
    public function all(UserEntity $user): array
    {
        $begun = $this->begun($user);
        $open = array_filter(
            $this->courses->all(),
            static fn(array $c): bool => $c['status'] === CourseEntity::PUBLISHED || ($c['status'] === CourseEntity::ARCHIVED && isset($begun[$c['id']])),
        );

        return array_values(array_map(static fn(array $c): array => $c + ['enrolled' => isset($begun[$c['id']])], $open));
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

        return $this->courses->view($course) + [
            'enrolled' => $enrollment !== null,
            'last_lesson_id' => $enrollment?->getLastLesson() === null ? null : (string) $enrollment->getLastLesson()->getId(),
        ];
    }

    /** « Start »: once, whatever the number of clicks. */
    public function enroll(CourseEntity $course, UserEntity $user): void
    {
        if ($this->enrollment($course, $user) === null) {
            $this->em->persist(new EnrollmentEntity($course, $user));
            $this->em->flush();
        }
    }

    public function readable(CourseEntity $course, UserEntity $user): bool
    {
        return match ($course->getStatus()) {
            CourseEntity::PUBLISHED => true,
            CourseEntity::ARCHIVED => $this->enrollment($course, $user) !== null,
            default => false,
        };
    }

    /**
     * Whether a video or a file is shown by a lesson this person may read.
     * Whether it may be taken away is asked apart: see downloadable().
     */
    public function shows(MediaAssetEntity|CourseFileEntity $content, UserEntity $user): bool
    {
        foreach ($this->lessonsOf($content) as $lesson) {
            if ($this->readable($lesson->getSection()->getCourse(), $user)) {
                return true;
            }
        }

        return false;
    }

    /** A file a person may take away: a resource, or the file of a lesson the creator let go. */
    public function downloadable(CourseFileEntity $file, UserEntity $user): bool
    {
        if ($file->getKind() === CourseFileEntity::ATTACHMENT) {
            return $this->shows($file, $user);
        }
        foreach ($this->lessonsOf($file) as $lesson) {
            if ($lesson->getFile() === $file && $lesson->isDownloadable() && $this->readable($lesson->getSection()->getCourse(), $user)) {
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

    /** @return array<string,true> The ids of the courses this person began. */
    private function begun(UserEntity $user): array
    {
        $ids = [];
        foreach ($this->em->getRepository(EnrollmentEntity::class)->findBy(['user' => $user]) as $enrollment) {
            $ids[(string) $enrollment->getCourse()->getId()] = true;
        }

        return $ids;
    }
}
