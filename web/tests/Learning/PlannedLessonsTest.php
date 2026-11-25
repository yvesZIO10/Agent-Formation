<?php

declare(strict_types=1);

namespace Tests\Learning;

use InvalidArgumentException;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\CourseSectionEntity;
use Learning\Domain\Entities\LessonEntity;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class PlannedLessonsTest extends TestCase
{
    public function testPlannedLessonStoresBriefAndFulfillsInPlace(): void
    {
        $ws = $this->createMock(WorkspaceEntity::class);
        $user = $this->createMock(UserEntity::class);
        $course = new CourseEntity($ws, $user, 'Sécurité entrepôt', 'fr');
        $section = new CourseSectionEntity($course, 'Module 1', 0);

        $lesson = new LessonEntity($section, LessonEntity::PLANNED, 'Les 3 réflexes vitaux', 0);
        self::assertTrue($lesson->isPlanned());
        self::assertSame(LessonEntity::PLANNED, $lesson->getType());

        $lesson->plan('Vidéo 2D animée 45 s sur les EPI et zones piétons.');
        self::assertSame('Vidéo 2D animée 45 s sur les EPI et zones piétons.', $lesson->getBody());

        $idBefore = (string) $lesson->getId();
        $lesson->fulfillAs(LessonEntity::TEXT);
        self::assertFalse($lesson->isPlanned());
        self::assertSame(LessonEntity::TEXT, $lesson->getType());
        self::assertSame($idBefore, (string) $lesson->getId());

        $lesson->write('# Fiche sécurité');
        self::assertSame('# Fiche sécurité', $lesson->getBody());
    }

    public function testCannotFulfillPlannedAsPlanned(): void
    {
        $ws = $this->createMock(WorkspaceEntity::class);
        $user = $this->createMock(UserEntity::class);
        $course = new CourseEntity($ws, $user, 'Formation', 'fr');
        $section = new CourseSectionEntity($course, 'Section 1', 0);
        $lesson = new LessonEntity($section, LessonEntity::PLANNED, 'Tuto Excel', 0);

        $this->expectException(InvalidArgumentException::class);
        $lesson->fulfillAs(LessonEntity::PLANNED);
    }
}
