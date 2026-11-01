<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use DateTimeImmutable;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Progression\ListLearningMemoryCardsRequestHandler;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Entities\LearningMemoryCardEntity;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLearningGoalRepository;
use Tests\Support\InMemoryLearningMemoryCardRepository;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ListLearningMemoryCardsRequestHandlerTest extends TestCase
{
    public function testListsGoalMemoryCardsByNextReviewDateOnly(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Developper ma strategie',
            GoalType::STRATEGY,
            CoachType::STRATEGY
        );
        $otherGoal = new LearningGoalEntity(
            $workspace,
            $user,
            'Ameliorer mon anglais',
            GoalType::PROFESSIONAL_ENGLISH,
            CoachType::ENGLISH
        );
        $later = (new LearningMemoryCardEntity(
            $goal,
            'Que verifier avant une decision ?',
            'Impact, risque, coherence business.',
            'Strategie'
        ))->scheduleNextReview(new DateTimeImmutable('+3 days'));
        $earlier = (new LearningMemoryCardEntity(
            $goal,
            'Comment arbitrer sous contrainte ?',
            'Prioriser impact, urgence et risque.',
            'Strategie'
        ))->scheduleNextReview(new DateTimeImmutable('+1 hour'));
        $other = (new LearningMemoryCardEntity(
            $otherGoal,
            'How to follow up?',
            'Ask for action and deadline.',
            'English'
        ))->scheduleNextReview(new DateTimeImmutable('-1 day'));
        $goals = (new InMemoryLearningGoalRepository())
            ->add($goal)
            ->add($otherGoal);
        $memoryCards = (new InMemoryLearningMemoryCardRepository())
            ->add($later)
            ->add($earlier)
            ->add($other);

        $response = (new ListLearningMemoryCardsRequestHandler($goals, $memoryCards))->handle(
            $this->request($workspace, $user)
                ->withAttribute('goal_id', (string) $goal->getId())
        );
        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('list', $json['object']);
        self::assertCount(2, $json['data']);
        self::assertSame((string) $earlier->getId(), $json['data'][0]['id']);
        self::assertSame((string) $later->getId(), $json['data'][1]['id']);
        self::assertSame((string) $goal->getId(), $json['data'][0]['goal_id']);
        self::assertSame((string) $goal->getId(), $json['data'][1]['goal_id']);
        self::assertNotSame((string) $other->getId(), $json['data'][0]['id']);
        self::assertNotSame((string) $other->getId(), $json['data'][1]['id']);
    }

    private function request(WorkspaceEntity $workspace, UserEntity $user): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user);
    }
}
