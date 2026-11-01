<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Progression\Application\Services\ActivityEvaluationContractValidator;
use Progression\Application\Services\ActivityEvaluator;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Progression\Domain\ValueObjects\LearningActivityType;
use Psr\Log\LoggerInterface;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLearningActivityAttemptRepository;

final class ProgressionAiLoggingPrivacyTest extends TestCase
{
    public function testEvaluationFallbackLogDoesNotContainUserAnswer(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $secretAnswer = 'SECRET_CLIENT_REVENUE_AND_PRIVATE_CONTEXT';
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux prioriser',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $session = new CoachSessionEntity($goal, 'Session Project Coach', 'learning_session.v2');
        $activity = new LearningActivityEntity(
            $session,
            LearningActivityType::PROJECT_TRIAGE,
            'Triage projet',
            'Identifiez la priorite.',
            'free_text',
            ['situation' => 'Le projet client est bloque.'],
            ['criteria' => ['prioritization']],
            1
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(
                'Activity evaluation fallback generated.',
                self::callback(fn (array $context): bool => !str_contains(json_encode($context, JSON_THROW_ON_ERROR), $secretAnswer))
            );

        (new ActivityEvaluator(
            new ActivityEvaluationContractValidator(),
            new InMemoryLearningActivityAttemptRepository(),
            logger: $logger
        ))->submit($activity, $secretAnswer);
    }
}
