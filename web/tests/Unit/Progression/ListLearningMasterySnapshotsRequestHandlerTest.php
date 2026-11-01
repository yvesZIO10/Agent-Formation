<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Progression\ListLearningMasterySnapshotsRequestHandler;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Entities\LearningMasterySnapshotEntity;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLearningGoalRepository;
use Tests\Support\InMemoryLearningMasterySnapshotRepository;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ListLearningMasterySnapshotsRequestHandlerTest extends TestCase
{
    public function testListsSnapshotsForAuthorizedGoal(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux prioriser',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $otherGoal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux vendre',
            GoalType::SALES,
            CoachType::SALES
        );
        $goals = (new InMemoryLearningGoalRepository())
            ->add($goal)
            ->add($otherGoal);
        $snapshots = (new InMemoryLearningMasterySnapshotRepository())
            ->add(new LearningMasterySnapshotEntity(
                $goal,
                'prioritization',
                'Priorisation',
                64,
                ['attempt_id' => 'attempt-1']
            ))
            ->add(new LearningMasterySnapshotEntity(
                $otherGoal,
                'objection_handling',
                'Objections',
                82,
                ['attempt_id' => 'attempt-2']
            ));

        $response = (new ListLearningMasterySnapshotsRequestHandler($goals, $snapshots))
            ->handle(
                $this->request($workspace, $user)
                    ->withAttribute('goal_id', (string) $goal->getId())
            );
        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('list', $json['object']);
        self::assertCount(1, $json['data']);
        self::assertSame('learning_mastery_snapshot', $json['data'][0]['object']);
        self::assertSame((string) $goal->getId(), $json['data'][0]['goal_id']);
        self::assertSame('prioritization', $json['data'][0]['target_key']);
        self::assertSame(64, $json['data'][0]['mastery_score']);
    }

    private function request(WorkspaceEntity $workspace, UserEntity $user): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user);
    }
}
