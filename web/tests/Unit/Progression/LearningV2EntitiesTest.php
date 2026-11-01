<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Entities\LearningMasterySnapshotEntity;
use Progression\Domain\Entities\LearningMemoryCardEntity;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Progression\Domain\ValueObjects\LearningActivityStatus;
use Progression\Domain\ValueObjects\LearningActivityType;
use Progression\Domain\ValueObjects\LearningEvaluationVerdict;
use Tests\Support\Fixtures;

final class LearningV2EntitiesTest extends TestCase
{
    public function testActivityAndAttemptStayScopedToTheSessionGoal(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux piloter mes projets',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $session = new CoachSessionEntity($goal, 'Session Project Coach', 'manual');
        $activity = new LearningActivityEntity(
            $session,
            LearningActivityType::PROJECT_TRIAGE,
            'Triage projet',
            'Identifiez le risque principal et la prochaine action.',
            'free_text',
            ['situation' => 'Un livrable client est en retard.'],
            ['criteria' => ['prioritization', 'business_relevance']],
            1
        );

        $attempt = (new LearningActivityAttemptEntity($activity, 'Je traite le blocage client.'))
            ->setEvaluation(
                ['score' => 74, 'verdict' => 'pass'],
                74,
                LearningEvaluationVerdict::PASS
            );

        self::assertSame($workspace, $activity->getWorkspace());
        self::assertSame($user, $activity->getUser());
        self::assertSame($goal, $activity->getGoal());
        self::assertSame($session, $activity->getSession());
        self::assertSame(LearningActivityStatus::READY, $activity->getStatus());
        self::assertSame($activity, $attempt->getActivity());
        self::assertSame($goal, $attempt->getGoal());
        self::assertSame(74, $attempt->getScore());
        self::assertSame(LearningEvaluationVerdict::PASS, $attempt->getVerdict());
    }

    public function testMemoryCardReviewClampsMasteryScore(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Developper une methode commerciale',
            GoalType::SALES,
            CoachType::SALES
        );
        $nextReview = new DateTimeImmutable('+2 days');
        $card = (new LearningMemoryCardEntity(
            $goal,
            'Comment repondre a une objection prix ?',
            'Reconnaitre, relier a la valeur, proposer une prochaine action.',
            'Vente B2B'
        ))->review(140, $nextReview);

        self::assertSame($goal, $card->getGoal());
        self::assertSame(100, $card->getMasteryScore());
        self::assertSame($nextReview->getTimestamp(), $card->getNextReviewAt()->getTimestamp());
        self::assertNotNull($card->getLastReviewedAt());
    }

    public function testMasterySnapshotUpdateClampsScoreAndStoresEvidence(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Structurer mes decisions',
            GoalType::STRATEGY,
            CoachType::STRATEGY
        );
        $snapshot = (new LearningMasterySnapshotEntity(
            $goal,
            'decision_quality',
            'Qualite de decision',
            20
        ))->update(-10, ['attempt_id' => 'attempt-1']);

        self::assertSame($goal, $snapshot->getGoal());
        self::assertSame('decision_quality', $snapshot->getTargetKey());
        self::assertSame(0, $snapshot->getMasteryScore());
        self::assertSame(['attempt_id' => 'attempt-1'], $snapshot->getEvidence());
    }
}
