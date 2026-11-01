<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Progression\UpdateLearningActivityRequestHandler;
use Presentation\Validation\Validator;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Progression\Domain\ValueObjects\LearningActivityStatus;
use Progression\Domain\ValueObjects\LearningActivityType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLearningActivityRepository;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class UpdateLearningActivityRequestHandlerTest extends TestCase
{
    public function testUpdatesAuthorizedActivityStatus(): void
    {
        [$activity, $activities, $workspace, $user] = $this->activityFixture();
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        $response = (new UpdateLearningActivityRequestHandler($validator, $activities))
            ->handle(
                $this->request($workspace, $user)
                    ->withAttribute('activity_id', (string) $activity->getId())
                    ->withParsedBody(['status' => 'archived'])
            );
        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('learning_activity', $json['object']);
        self::assertArrayNotHasKey('status', $json);
        self::assertSame('Case study', $json['label']);
        self::assertSame(LearningActivityStatus::ARCHIVED, $activity->getStatus());
    }

    public function testCanMarkActivityAsNeedsReview(): void
    {
        [$activity, $activities, $workspace, $user] = $this->activityFixture();
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        $response = (new UpdateLearningActivityRequestHandler($validator, $activities))
            ->handle(
                $this->request($workspace, $user)
                    ->withAttribute('activity_id', (string) $activity->getId())
                    ->withParsedBody(['status' => 'needs_review'])
            );
        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertArrayNotHasKey('status', $json);
        self::assertSame(LearningActivityStatus::NEEDS_REVIEW, $activity->getStatus());
    }

    public function testCanMarkActivityAsIgnored(): void
    {
        [$activity, $activities, $workspace, $user] = $this->activityFixture();
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        $response = (new UpdateLearningActivityRequestHandler($validator, $activities))
            ->handle(
                $this->request($workspace, $user)
                    ->withAttribute('activity_id', (string) $activity->getId())
                    ->withParsedBody(['status' => 'ignored'])
            );
        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertArrayNotHasKey('status', $json);
        self::assertSame(LearningActivityStatus::IGNORED, $activity->getStatus());
    }

    /**
     * @return array{0:LearningActivityEntity,1:InMemoryLearningActivityRepository,2:WorkspaceEntity,3:UserEntity}
     */
    private function activityFixture(): array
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
            ['situation' => 'Le projet client est bloque.'],
            ['criteria' => ['prioritization']],
            1
        );
        $activities = (new InMemoryLearningActivityRepository())->add($activity);

        return [$activity, $activities, $workspace, $user];
    }

    private function request(WorkspaceEntity $workspace, UserEntity $user): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user);
    }
}
