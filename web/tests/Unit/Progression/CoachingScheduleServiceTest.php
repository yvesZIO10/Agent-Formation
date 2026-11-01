<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Progression\Application\Services\CoachingScheduleService;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\CoachingFrequency;
use Progression\Domain\ValueObjects\GoalType;
use Tests\Support\Fixtures;

final class CoachingScheduleServiceTest extends TestCase
{
    public function testManualGoalIsNeverDueForCron(): void
    {
        $goal = $this->goal();

        self::assertFalse((new CoachingScheduleService())->isDue(
            $goal,
            new DateTimeImmutable('2026-06-04 09:00:00')
        ));
    }

    public function testDailyGoalIsDueAfterScheduledTime(): void
    {
        $goal = $this->goal();
        $goal
            ->setFrequency(CoachingFrequency::DAILY)
            ->setScheduleTime('08:30');

        $service = new CoachingScheduleService();

        self::assertFalse($service->isDue($goal, new DateTimeImmutable('2026-06-04 08:29:00')));
        self::assertTrue($service->isDue($goal, new DateTimeImmutable('2026-06-04 08:30:00')));
    }

    public function testInvalidScheduleTimeIsIgnored(): void
    {
        $goal = $this->goal();
        $goal
            ->setFrequency(CoachingFrequency::DAILY)
            ->setScheduleTime('9:5');

        self::assertTrue((new CoachingScheduleService())->isDue(
            $goal,
            new DateTimeImmutable('2026-06-04 00:01:00')
        ));
    }

    public function testSelectedDaysMustMatchCurrentDay(): void
    {
        $goal = $this->goal();
        $goal
            ->setFrequency(CoachingFrequency::SELECTED_DAYS)
            ->setScheduleDays(['4']);

        $service = new CoachingScheduleService();

        self::assertTrue($service->isDue($goal, new DateTimeImmutable('2026-06-04 09:00:00')));
        self::assertFalse($service->isDue($goal, new DateTimeImmutable('2026-06-05 09:00:00')));
    }

    private function goal(): LearningGoalEntity
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        return new LearningGoalEntity(
            $workspace,
            $user,
            'Improve professional English',
            GoalType::PROFESSIONAL_ENGLISH,
            CoachType::ENGLISH
        );
    }
}
