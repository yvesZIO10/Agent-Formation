<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Progression\Application\Services\CoachFeedbackContextBuilder;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\CoachSessionFeedbackEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\CoachSessionFeedbackRating;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryCoachSessionFeedbackRepository;

final class CoachFeedbackContextBuilderTest extends TestCase
{
    public function testBuildsFeedbackContextForOneGoalOnly(): void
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

        $session = new CoachSessionEntity($goal, 'English Coach', 'manual');
        $otherSession = new CoachSessionEntity($otherGoal, 'Sales Coach', 'manual');
        $feedback = (new CoachSessionFeedbackEntity($session, CoachSessionFeedbackRating::TOO_DIFFICULT))
            ->setComment('More examples please.');
        $otherFeedback = (new CoachSessionFeedbackEntity($otherSession, CoachSessionFeedbackRating::NOT_RELEVANT))
            ->setComment('This belongs to sales.');

        $repo = (new InMemoryCoachSessionFeedbackRepository())
            ->add($feedback)
            ->add($otherFeedback);

        $context = (new CoachFeedbackContextBuilder($repo))->build($goal);

        self::assertSame((string) $goal->getId(), $context['goal_id']);
        self::assertSame(['too_difficult' => 1], $context['recent_ratings']);
        self::assertSame(['More examples please.'], $context['recent_comments']);
        self::assertContains('Reduce difficulty and add more scaffolding.', $context['adjustments']);
        self::assertNotContains('This belongs to sales.', $context['recent_comments']);
    }
}
