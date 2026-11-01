<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Ai\Application\Services\EditorDocumentFormatter;
use Progression\Application\Services\ActivityLearningSourceService;
use Progression\Application\Services\CoachContextCollector;
use Progression\Application\Services\CoachDocumentLearningSourceCollector;
use Progression\Application\Services\CoachEvidencePackBuilder;
use Progression\Application\Services\CoachGenerationService;
use Progression\Application\Services\CoachPublicationPolicy;
use Progression\Application\Services\ConversationLearningSourceCollector;
use Progression\Application\Services\LearningSessionGenerator;
use Progression\Application\Services\WorkFolderItemLearningSourceCollector;
use Progression\Application\Services\WorkFolderProjectLearningSourceCollector;
use Progression\Application\Services\WorkFolderTaskLearningSourceCollector;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Exceptions\CoachGenerationUnavailableException;
use Progression\Domain\Exceptions\CoachSessionGenerationFailedException;
use Progression\Domain\ValueObjects\CoachGenerationReason;
use Progression\Domain\ValueObjects\CoachGenerationStatus;
use Progression\Domain\ValueObjects\CoachGenerationTrigger;
use Progression\Domain\ValueObjects\CoachSessionStatus;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryActivityLearningSourceRepository;
use Tests\Support\InMemoryCoachGenerationAttemptRepository;
use Tests\Support\InMemoryCoachSessionRepository;
use Tests\Support\InMemoryLibraryItemRepository;

final class CoachGenerationServiceTest extends TestCase
{
    public function testProviderFailureCreatesFailedAttemptWithoutPublishingContent(): void
    {
        $goal = $this->goal();
        $sessions = new InMemoryCoachSessionRepository();
        $attempts = new InMemoryCoachGenerationAttemptRepository();
        $generator = $this->createMock(LearningSessionGenerator::class);
        $generator->expects(self::once())
            ->method('generate')
            ->willThrowException(new CoachSessionGenerationFailedException(
                CoachGenerationReason::PROVIDER_UNAVAILABLE,
                'Provider unavailable.'
            ));

        try {
            $this->service($sessions, $attempts, $generator, $goal)->generate($goal);
            self::fail('Provider failures must be explicit.');
        } catch (CoachSessionGenerationFailedException $th) {
            self::assertSame(CoachGenerationReason::PROVIDER_UNAVAILABLE, $th->reason());
        }

        $storedAttempts = iterator_to_array($attempts->filterByGoal($goal));
        self::assertCount(1, $storedAttempts);
        self::assertSame(CoachGenerationStatus::FAILED, $storedAttempts[0]->getStatus());
        self::assertSame(CoachGenerationReason::PROVIDER_UNAVAILABLE, $storedAttempts[0]->getReason());
        self::assertNull($storedAttempts[0]->getSession());
        self::assertSame(0, $sessions->filterByGoal($goal)->count());
    }

    public function testQualityRejectedGenerationCreatesQuarantinedAttempt(): void
    {
        $goal = $this->goal();
        $sessions = new InMemoryCoachSessionRepository();
        $attempts = new InMemoryCoachGenerationAttemptRepository();
        $generator = $this->createMock(LearningSessionGenerator::class);
        $generator->expects(self::once())
            ->method('generate')
            ->willThrowException(new CoachSessionGenerationFailedException(
                CoachGenerationReason::QUALITY_REJECTED,
                'Quality rejected.'
            ));

        try {
            $this->service($sessions, $attempts, $generator, $goal)->generate($goal);
            self::fail('Quality rejected sessions must be quarantined.');
        } catch (CoachSessionGenerationFailedException $th) {
            self::assertSame(CoachGenerationReason::QUALITY_REJECTED, $th->reason());
        }

        $storedAttempts = iterator_to_array($attempts->filterByGoal($goal));
        self::assertCount(1, $storedAttempts);
        self::assertSame(CoachGenerationStatus::QUARANTINED, $storedAttempts[0]->getStatus());
        self::assertSame(CoachGenerationReason::QUALITY_REJECTED, $storedAttempts[0]->getReason());
        self::assertSame(1, $storedAttempts[0]->getSourceCount());
        self::assertSame(['task' => 1], $storedAttempts[0]->getSourceTypeCounts());
        self::assertSame(1, $storedAttempts[0]->getEvidenceCount());
        self::assertSame(['task' => 1], $storedAttempts[0]->getEvidenceTypeCounts());
        self::assertSame('quality_rejected', $storedAttempts[0]->getQualityRejectionCode());
        self::assertNull($storedAttempts[0]->getSession());
    }

    public function testNoEligibleSourcesFailsBeforeGeneratingContent(): void
    {
        $goal = $this->goal();
        $sessions = new InMemoryCoachSessionRepository();
        $attempts = new InMemoryCoachGenerationAttemptRepository();
        $generator = $this->createMock(LearningSessionGenerator::class);
        $generator->expects(self::never())->method('generate');

        try {
            $this->service($sessions, $attempts, $generator, $goal, withSource: false)->generate($goal);
            self::fail('Empty Coach context must fail explicitly.');
        } catch (CoachSessionGenerationFailedException $th) {
            self::assertSame(CoachGenerationReason::INSUFFICIENT_SOURCES, $th->reason());
        }

        $storedAttempts = iterator_to_array($attempts->filterByGoal($goal));
        self::assertCount(1, $storedAttempts);
        self::assertSame(CoachGenerationStatus::FAILED, $storedAttempts[0]->getStatus());
        self::assertSame(CoachGenerationReason::INSUFFICIENT_SOURCES, $storedAttempts[0]->getReason());
        self::assertSame(0, $storedAttempts[0]->getSourceCount());
        self::assertSame([], $storedAttempts[0]->getSourceTypeCounts());
        self::assertSame(0, $sessions->filterByGoal($goal)->count());
    }

    public function testNonPublishableGeneratedSessionIsQuarantinedAndFailed(): void
    {
        $goal = $this->goal();
        $sessions = new InMemoryCoachSessionRepository();
        $attempts = new InMemoryCoachGenerationAttemptRepository();
        $session = (new CoachSessionEntity($goal, 'Session fallback', 'learning_session.v2', [
            'content_source' => 'fallback',
            'quality_status' => 'degraded_fallback',
        ]))->setRelevanceScore(90);
        $generator = $this->createMock(LearningSessionGenerator::class);
        $generator->expects(self::once())
            ->method('generate')
            ->willReturn($session);

        try {
            $this->service($sessions, $attempts, $generator, $goal)->generate(
                $goal,
                trigger: CoachGenerationTrigger::MANUAL
            );
            self::fail('Non-publishable sessions must never be returned.');
        } catch (CoachSessionGenerationFailedException $th) {
            self::assertSame(CoachGenerationReason::QUALITY_REJECTED, $th->reason());
        }

        $storedAttempts = iterator_to_array($attempts->filterByGoal($goal));
        self::assertCount(1, $storedAttempts);
        self::assertSame(CoachGenerationStatus::QUARANTINED, $storedAttempts[0]->getStatus());
        self::assertSame(CoachGenerationReason::QUALITY_REJECTED, $storedAttempts[0]->getReason());
        self::assertNull($storedAttempts[0]->getSession());
        self::assertSame(CoachSessionStatus::FAILED, $session->getStatus());
    }

    public function testGloballyDisabledCoachRefusesGenerationBeforeCreatingContent(): void
    {
        $goal = $this->goal();
        $sessions = new InMemoryCoachSessionRepository();
        $attempts = new InMemoryCoachGenerationAttemptRepository();
        $generator = $this->createMock(LearningSessionGenerator::class);
        $generator->expects(self::never())->method('generate');

        try {
            $this->service($sessions, $attempts, $generator, $goal, false)->generate($goal);
            self::fail('Globally disabled Coach must refuse generation.');
        } catch (CoachGenerationUnavailableException $th) {
            self::assertSame('coach_disabled', $th->reason());
        }

        $storedAttempts = iterator_to_array($attempts->filterByGoal($goal));
        self::assertCount(1, $storedAttempts);
        self::assertSame(CoachGenerationStatus::FAILED, $storedAttempts[0]->getStatus());
        self::assertSame(CoachGenerationReason::COACH_DISABLED, $storedAttempts[0]->getReason());
        self::assertNull($storedAttempts[0]->getSession());
        self::assertSame(0, $sessions->filterByGoal($goal)->count());
    }

    private function service(
        InMemoryCoachSessionRepository $sessions,
        InMemoryCoachGenerationAttemptRepository $attempts,
        LearningSessionGenerator $generator,
        LearningGoalEntity $goal,
        bool $isCoachFeatureEnabled = true,
        bool $withSource = true
    ): CoachGenerationService {
        $sourceRepo = new InMemoryActivityLearningSourceRepository();
        if ($withSource) {
            $sourceRepo->add(new ActivityLearningSourceEntity(
                $goal->getWorkspace(),
                $goal->getUser(),
                ActivityLearningSourceType::TASK,
                'Prioriser la livraison client ADS avant vendredi.',
                'task-test'
            ));
        }

        return new CoachGenerationService(
            $sessions,
            $attempts,
            $generator,
            new CoachContextCollector(
                new ActivityLearningSourceService($sourceRepo),
                $this->emptyCollector(WorkFolderTaskLearningSourceCollector::class),
                $this->emptyCollector(WorkFolderItemLearningSourceCollector::class),
                $this->emptyCollector(WorkFolderProjectLearningSourceCollector::class),
                $this->emptyCollector(ConversationLearningSourceCollector::class),
                new CoachDocumentLearningSourceCollector(
                    new InMemoryLibraryItemRepository(),
                    new EditorDocumentFormatter()
                )
            ),
            new CoachEvidencePackBuilder(),
            new CoachPublicationPolicy(),
            $isCoachFeatureEnabled
        );
    }

    /**
     * @template T of object
     * @param class-string<T> $className
     * @return T
     */
    private function emptyCollector(string $className): object
    {
        $collector = $this->createMock($className);
        $collector->method('collect')->willReturn([]);

        return $collector;
    }

    private function goal(): LearningGoalEntity
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        return new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux prioriser',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
    }
}
