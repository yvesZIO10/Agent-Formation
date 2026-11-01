<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Tests\Support\Fixtures;

final class LearningGoalEntityTest extends TestCase
{
    public function testCoachProgramsAllowRealUserContextByDefault(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Improve productivity',
            GoalType::PRODUCTIVITY,
            CoachType::PRODUCTIVITY
        );

        self::assertSame(
            [
                ActivityLearningSourceType::AI_CONVERSATION->value,
                ActivityLearningSourceType::TASK->value,
                ActivityLearningSourceType::NOTE->value,
                ActivityLearningSourceType::PROJECT->value,
                ActivityLearningSourceType::DOCUMENT->value,
            ],
            $goal->getAllowedSourceTypes()
        );
    }

    public function testEmptyAllowedSourceTypesMeansNoSourceIsAllowed(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Improve professional English',
            GoalType::PROFESSIONAL_ENGLISH,
            CoachType::ENGLISH
        );

        $goal->setAllowedSourceTypes([]);

        self::assertSame([], $goal->getAllowedSourceTypes());
        self::assertFalse($goal->allowsSourceType(ActivityLearningSourceType::AI_CONVERSATION));
        self::assertFalse($goal->allowsSourceType(ActivityLearningSourceType::TASK));
    }

    public function testLegacyDefaultSourceTypesAreDetectableForRepair(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Improve professional English',
            GoalType::PROFESSIONAL_ENGLISH,
            CoachType::ENGLISH
        );

        $goal->setAllowedSourceTypes([
            ActivityLearningSourceType::AI_CONVERSATION->value,
            ActivityLearningSourceType::TASK->value,
        ]);

        self::assertTrue($goal->usesLegacyDefaultSourceTypes());

        $goal->setAllowedSourceTypes(LearningGoalEntity::defaultAllowedSourceTypes());

        self::assertFalse($goal->usesLegacyDefaultSourceTypes());
    }
}
