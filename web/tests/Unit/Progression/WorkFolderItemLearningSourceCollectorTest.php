<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Progression\Application\Services\WorkFolderItemLearningSourceCollector;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryWorkFolderItemRepository;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class WorkFolderItemLearningSourceCollectorTest extends TestCase
{
    public function testCollectsNotesWhenSourceTypeIsAllowed(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'AI Builder', $user);
        $note = (new WorkFolderItemEntity($folder, WorkFolderItemType::NOTE, 'Documentation IA', $user))
            ->setBody('Je dois preparer la documentation avant vendredi.');

        $items = (new InMemoryWorkFolderItemRepository())->add($note);
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Improve professional English',
            GoalType::PROFESSIONAL_ENGLISH,
            CoachType::ENGLISH
        );
        $goal->setAllowedSourceTypes(['note']);

        $sources = (new WorkFolderItemLearningSourceCollector($items))->collect($goal);

        self::assertCount(1, $sources);
        self::assertSame(ActivityLearningSourceType::NOTE, $sources[0]->getSourceType());
        self::assertStringContainsString('Documentation IA', $sources[0]->getSourceText());
        self::assertStringContainsString('avant vendredi', $sources[0]->getSourceText());
        self::assertSame('AI Builder', $sources[0]->getMetadata()['project_name']);
    }

    public function testSkipsNotesWhenSourceTypeIsNotAllowed(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'AI Builder', $user);
        $note = new WorkFolderItemEntity($folder, WorkFolderItemType::NOTE, 'Documentation IA', $user);

        $items = (new InMemoryWorkFolderItemRepository())->add($note);
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Improve job skills',
            GoalType::JOB_SKILLS,
            CoachType::SKILL
        );
        $goal->setAllowedSourceTypes(['task']);

        $sources = (new WorkFolderItemLearningSourceCollector($items))->collect($goal);

        self::assertSame([], $sources);
    }

    public function testSkipsNotesFromExcludedProjects(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Internal', $user);
        $note = new WorkFolderItemEntity($folder, WorkFolderItemType::NOTE, 'Private strategy', $user);

        $items = (new InMemoryWorkFolderItemRepository())->add($note);
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Improve professional English',
            GoalType::PROFESSIONAL_ENGLISH,
            CoachType::ENGLISH
        );
        $goal
            ->setAllowedSourceTypes(['note'])
            ->setExcludedProjectIds([(string) $folder->getId()]);

        $sources = (new WorkFolderItemLearningSourceCollector($items))->collect($goal);

        self::assertSame([], $sources);
    }
}
