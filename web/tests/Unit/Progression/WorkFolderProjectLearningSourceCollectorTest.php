<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Progression\Application\Services\WorkFolderProjectLearningSourceCollector;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryWorkFolderRepository;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class WorkFolderProjectLearningSourceCollectorTest extends TestCase
{
    public function testCollectsProjectsWhenSourceTypeIsAllowed(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $project = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'AI Builder', $user))
            ->setSummary('Documentation client et backlog de lancement.');

        $folders = (new InMemoryWorkFolderRepository())->add($project);
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Improve project management',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $goal->setAllowedSourceTypes(['project']);

        $sources = (new WorkFolderProjectLearningSourceCollector($folders))->collect($goal);

        self::assertCount(1, $sources);
        self::assertSame(ActivityLearningSourceType::PROJECT, $sources[0]->getSourceType());
        self::assertStringContainsString('AI Builder', $sources[0]->getSourceText());
        self::assertStringContainsString('backlog de lancement', $sources[0]->getSourceText());
    }

    public function testSkipsProjectsWhenSourceTypeIsNotAllowed(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $project = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'AI Builder', $user);

        $folders = (new InMemoryWorkFolderRepository())->add($project);
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Improve professional English',
            GoalType::PROFESSIONAL_ENGLISH,
            CoachType::ENGLISH
        );
        $goal->setAllowedSourceTypes(['task']);

        $sources = (new WorkFolderProjectLearningSourceCollector($folders))->collect($goal);

        self::assertSame([], $sources);
    }

    public function testSkipsExcludedProjects(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $project = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Private Launch', $user);

        $folders = (new InMemoryWorkFolderRepository())->add($project);
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Improve project management',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $goal
            ->setAllowedSourceTypes(['project'])
            ->setExcludedProjectIds([(string) $project->getId()]);

        $sources = (new WorkFolderProjectLearningSourceCollector($folders))->collect($goal);

        self::assertSame([], $sources);
    }
}
