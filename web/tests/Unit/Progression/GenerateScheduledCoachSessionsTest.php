<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use Cron\Domain\Events\CronEvent;
use DateTimeInterface;
use PHPUnit\Framework\TestCase;
use Progression\Application\Services\CoachGenerationService;
use Progression\Application\Services\CoachPublicationPolicy;
use Progression\Application\Services\CoachingScheduleService;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\CoachGenerationTrigger;
use Progression\Domain\ValueObjects\CoachSessionStatus;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\CoachingFrequency;
use Progression\Domain\ValueObjects\GoalType;
use Progression\Infrastructure\Listeners\GenerateScheduledCoachSessions;
use ReflectionClass;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryCoachSessionRepository;
use Tests\Support\InMemoryLearningGoalRepository;

final class GenerateScheduledCoachSessionsTest extends TestCase
{
    public function testScheduledGenerationUsesLearningSessionV2Generator(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = (new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux prioriser mes projets',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        ))->setFrequency(CoachingFrequency::DAILY);
        $session = new CoachSessionEntity($goal, 'Session v2 planifiee', 'learning_session.v2');
        $generation = $this->createMock(CoachGenerationService::class);
        $generation->expects(self::once())
            ->method('generate')
            ->with(
                $goal,
                self::callback(static fn(mixed $date): bool => $date instanceof DateTimeInterface),
                self::callback(static fn(mixed $date): bool => $date instanceof DateTimeInterface),
                CoachGenerationTrigger::SCHEDULED
            )
            ->willReturn($session);

        (new GenerateScheduledCoachSessions(
            (new InMemoryLearningGoalRepository())->add($goal),
            new InMemoryCoachSessionRepository(),
            new CoachingScheduleService(),
            $generation,
            new CoachPublicationPolicy()
        ))(new CronEvent());

        $parameter = (new ReflectionClass(GenerateScheduledCoachSessions::class))
            ->getConstructor()
            ?->getParameters()[3] ?? null;

        self::assertSame(CoachGenerationService::class, (string) $parameter?->getType());
    }

    public function testScheduledGenerationSkipsGoalAlreadyGeneratedToday(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = (new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux prioriser mes projets',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        ))->setFrequency(CoachingFrequency::DAILY);
        $qualitySession = (new CoachSessionEntity($goal, 'Session deja generee', 'learning_session.v2', [
            'content_source' => 'ai',
            'quality_status' => 'ai_validated',
        ]))
            ->setStatus(CoachSessionStatus::READY)
            ->setRelevanceScore(75);
        $sessions = (new InMemoryCoachSessionRepository())->add($qualitySession);
        $generation = $this->createMock(CoachGenerationService::class);
        $generation->expects(self::never())->method('generate');

        (new GenerateScheduledCoachSessions(
            (new InMemoryLearningGoalRepository())->add($goal),
            $sessions,
            new CoachingScheduleService(),
            $generation,
            new CoachPublicationPolicy()
        ))(new CronEvent());
    }

    public function testScheduledGenerationRetriesWhenTodaySessionIsQuarantined(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = (new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux prioriser mes projets',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        ))->setFrequency(CoachingFrequency::DAILY);
        $lowRelevanceSession = (new CoachSessionEntity($goal, 'Session faible qualite', 'learning_session.v2'))
            ->setRelevanceScore(25);
        $sessions = (new InMemoryCoachSessionRepository())->add($lowRelevanceSession);
        $generation = $this->createMock(CoachGenerationService::class);
        $generation->expects(self::once())->method('generate');

        (new GenerateScheduledCoachSessions(
            (new InMemoryLearningGoalRepository())->add($goal),
            $sessions,
            new CoachingScheduleService(),
            $generation,
            new CoachPublicationPolicy()
        ))(new CronEvent());
    }

    public function testScheduledGenerationCapsRetryAtTwoPerDay(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = (new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux prioriser mes projets',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        ))->setFrequency(CoachingFrequency::DAILY);
        $first = (new CoachSessionEntity($goal, 'Premiere tentative', 'learning_session.v2'))
            ->setRelevanceScore(20);
        $second = (new CoachSessionEntity($goal, 'Deuxieme tentative', 'learning_session.v2'))
            ->setRelevanceScore(15);
        $sessions = (new InMemoryCoachSessionRepository())->add($first)->add($second);
        $generation = $this->createMock(CoachGenerationService::class);
        $generation->expects(self::never())->method('generate');

        (new GenerateScheduledCoachSessions(
            (new InMemoryLearningGoalRepository())->add($goal),
            $sessions,
            new CoachingScheduleService(),
            $generation,
            new CoachPublicationPolicy()
        ))(new CronEvent());
    }
}
