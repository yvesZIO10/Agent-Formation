<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Progression\Application\Services\ActivityEvaluationContentGenerator;
use Progression\Application\Services\ActivityEvaluationContractValidator;
use Progression\Application\Services\ActivityEvaluator;
use Progression\Application\Services\MemoryCardContentGenerator;
use Progression\Application\Services\MemoryCardService;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Entities\LearningMemoryCardEntity;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Progression\Domain\ValueObjects\LearningActivityType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLearningActivityAttemptRepository;
use Tests\Support\InMemoryLearningMemoryCardRepository;

final class MemoryCardServiceTest extends TestCase
{
    public function testReviewStoresMasteryAndSchedulesNextReview(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Developper ma strategie',
            GoalType::STRATEGY,
            CoachType::STRATEGY
        );
        $card = new LearningMemoryCardEntity(
            $goal,
            'Que verifier avant une decision ?',
            'Impact, risque, coherence business.',
            'Strategie'
        );
        $repo = (new InMemoryLearningMemoryCardRepository())->add($card);

        $reviewed = (new MemoryCardService($repo))->review($card, 88);

        self::assertSame(88, $reviewed->getMasteryScore());
        self::assertNotNull($reviewed->getLastReviewedAt());
        self::assertNotNull($reviewed->getNextReviewAt());
        self::assertSame(1, $repo->filterByGoal($goal)->count());
    }

    public function testFailedReviewIsScheduledSoonerThanEasyReview(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Developper ma strategie',
            GoalType::STRATEGY,
            CoachType::STRATEGY
        );
        $failedCard = (new LearningMemoryCardEntity(
            $goal,
            'Que verifier avant une decision ?',
            'Impact, risque, coherence business.',
            'Strategie'
        ))->setDifficulty('normal');
        $easyCard = (new LearningMemoryCardEntity(
            $goal,
            'Comment valider une decision ?',
            'Confirmer le risque et la prochaine action.',
            'Strategie'
        ))->setDifficulty('normal');
        $repo = (new InMemoryLearningMemoryCardRepository())
            ->add($failedCard)
            ->add($easyCard);
        $service = new MemoryCardService($repo);

        $failed = $service->review($failedCard, 20);
        $easy = $service->review($easyCard, 95);

        self::assertNotNull($failed->getNextReviewAt());
        self::assertNotNull($easy->getNextReviewAt());
        self::assertLessThan(
            $easy->getNextReviewAt()->getTimestamp(),
            $failed->getNextReviewAt()->getTimestamp()
        );
    }

    public function testHardCardStaysCloserThanEasyCardAfterSuccessfulReview(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Developper ma strategie',
            GoalType::STRATEGY,
            CoachType::STRATEGY
        );
        $hardCard = (new LearningMemoryCardEntity(
            $goal,
            'Point difficile ?',
            'A retravailler vite.',
            'Strategie'
        ))->setDifficulty('hard');
        $easyCard = (new LearningMemoryCardEntity(
            $goal,
            'Point acquis ?',
            'A revoir plus tard.',
            'Strategie'
        ))->setDifficulty('easy');
        $repo = (new InMemoryLearningMemoryCardRepository())
            ->add($hardCard)
            ->add($easyCard);
        $service = new MemoryCardService($repo);

        $hard = $service->review($hardCard, 95);
        $easy = $service->review($easyCard, 95);

        self::assertLessThan(
            $easy->getNextReviewAt()?->getTimestamp(),
            $hard->getNextReviewAt()?->getTimestamp()
        );
    }

    public function testWeakAttemptCreatesContextualMemoryCard(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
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
            ['situation' => 'Le lancement client est bloque.'],
            ['criteria' => ['prioritization']],
            1
        );
        $memoryCards = new InMemoryLearningMemoryCardRepository();
        $generator = $this->createMock(ActivityEvaluationContentGenerator::class);
        $generator
            ->method('generate')
            ->willReturnCallback(
                static fn(LearningActivityEntity $activity, LearningActivityAttemptEntity $attempt): array => [
                    'schema_version' => 'activity_evaluation.v1',
                    'attempt_id' => (string) $attempt->getId(),
                    'score' => 32,
                    'verdict' => 'remediate',
                    'mastery_delta' => ['target_id' => 'prioritization', 'change' => -0.08],
                    'strengths' => [],
                    'issues' => [
                        [
                            'type' => 'prioritization',
                            'severity' => 'high',
                            'evidence' => 'Je relance.',
                            'explanation' => 'La priorite et la prochaine action ne sont pas assez explicites.',
                        ],
                    ],
                    'corrected_answer' => 'Priorite: securiser le lancement client. Action: nommer le responsable et l echeance.',
                    'why_it_is_better' => 'La correction transforme une relance vague en action mesurable.',
                    'next_step' => ['action' => 'remediate', 'reason' => 'La notion doit etre consolidee.'],
                ]
            );

        (new ActivityEvaluator(
            new ActivityEvaluationContractValidator(),
            new InMemoryLearningActivityAttemptRepository(),
            null,
            $generator,
            memoryCardService: new MemoryCardService($memoryCards)
        ))->submit($activity, 'Je relance.');

        $stored = iterator_to_array($memoryCards->filterByGoal($goal));

        self::assertCount(1, $stored);
        self::assertSame($activity, $stored[0]->getSourceActivity());
        self::assertSame($session, $stored[0]->getSourceSession());
        self::assertStringContainsString('Triage projet', $stored[0]->getFront());
        self::assertStringContainsString('Priorite:', $stored[0]->getBack());
        self::assertSame('hard', $stored[0]->getDifficulty());
        self::assertNotNull($stored[0]->getNextReviewAt());
    }

    public function testWeakAttemptUsesAiGeneratedMemoryCard(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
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
            ['situation' => 'Le lancement ADS est bloque par un risque budget.'],
            ['criteria' => ['prioritization']],
            1
        );
        $memoryCards = new InMemoryLearningMemoryCardRepository();
        $evaluationGenerator = $this->createMock(ActivityEvaluationContentGenerator::class);
        $evaluationGenerator
            ->method('generate')
            ->willReturnCallback(
                static fn(LearningActivityEntity $activity, LearningActivityAttemptEntity $attempt): array => [
                    'schema_version' => 'activity_evaluation.v1',
                    'attempt_id' => (string) $attempt->getId(),
                    'score' => 36,
                    'verdict' => 'remediate',
                    'mastery_delta' => ['target_id' => 'prioritization', 'change' => -0.08],
                    'strengths' => [],
                    'issues' => [
                        [
                            'type' => 'prioritization',
                            'severity' => 'high',
                            'evidence' => 'Je relance Yves.',
                            'explanation' => 'La relance ne nomme ni le risque budget ni la prochaine decision.',
                        ],
                    ],
                    'corrected_answer' => 'Priorite: lever le risque budget ADS. Action: demander a Yves un arbitrage budget avant vendredi.',
                    'why_it_is_better' => 'La correction transforme une relance vague en decision mesurable.',
                    'next_step' => ['action' => 'remediate', 'reason' => 'Le reflexe doit etre memorise.'],
                ]
            );
        $memoryGenerator = $this->createMock(MemoryCardContentGenerator::class);
        $memoryGenerator
            ->expects(self::once())
            ->method('generate')
            ->with(self::isInstanceOf(LearningActivityAttemptEntity::class))
            ->willReturn([
                'front' => 'Quel reflexe memoriser quand une relance projet reste trop vague ?',
                'back' => 'Nommer le blocage, le responsable et l echeance: ici, lever le risque budget ADS avec Yves avant vendredi.',
                'context' => 'Le lancement ADS est bloque par un risque budget.',
                'difficulty' => 'hard',
            ]);

        (new ActivityEvaluator(
            new ActivityEvaluationContractValidator(),
            new InMemoryLearningActivityAttemptRepository(),
            null,
            $evaluationGenerator,
            memoryCardService: new MemoryCardService($memoryCards, $memoryGenerator)
        ))->submit($activity, 'Je relance Yves.');

        $stored = iterator_to_array($memoryCards->filterByGoal($goal));

        self::assertCount(1, $stored);
        self::assertSame('Quel reflexe memoriser quand une relance projet reste trop vague ?', $stored[0]->getFront());
        self::assertSame('Nommer le blocage, le responsable et l echeance: ici, lever le risque budget ADS avec Yves avant vendredi.', $stored[0]->getBack());
        self::assertSame('Le lancement ADS est bloque par un risque budget.', $stored[0]->getContext());
        self::assertSame('hard', $stored[0]->getDifficulty());
        self::assertSame($activity, $stored[0]->getSourceActivity());
    }
}
