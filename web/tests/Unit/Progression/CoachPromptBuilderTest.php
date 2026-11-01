<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Progression\Application\Services\CoachPromptBuilder;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Tests\Support\Fixtures;

final class CoachPromptBuilderTest extends TestCase
{
    public function testPromptIsScopedToASingleGoal(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Improve professional English',
            GoalType::PROFESSIONAL_ENGLISH,
            CoachType::ENGLISH
        );
        $otherGoal = new LearningGoalEntity(
            $workspace,
            $user,
            'Improve sales',
            GoalType::SALES,
            CoachType::SALES
        );
        $source = new ActivityLearningSourceEntity(
            $workspace,
            $user,
            ActivityLearningSourceType::TASK,
            'Je dois envoyer la proposition client demain.'
        );

        $payload = (new CoachPromptBuilder())->build($goal, [$source]);

        self::assertSame((string) $goal->getId(), $payload['goal_id']);
        self::assertNotSame((string) $otherGoal->getId(), $payload['goal_id']);
        self::assertSame('english', $payload['coach_type']);
        self::assertSame('Je dois envoyer la proposition client demain.', $payload['sources'][0]['text']);
        self::assertContains('Do not mix content from other goals or coaches.', $payload['rules']);
    }
}
