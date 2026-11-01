<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Progression\RetryLearningActivityRequestHandler;
use Presentation\Validation\Validator;
use Progression\Application\Services\AdaptiveRemediationService;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Progression\Domain\ValueObjects\LearningActivityType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLearningActivityRepository;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class RetryLearningActivityRequestHandlerTest extends TestCase
{
    public function testDoesNotCreateRetryActivityWhenAiIsUnavailable(): void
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
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        $response = (new RetryLearningActivityRequestHandler(
            $validator,
            $activities,
            new AdaptiveRemediationService($activities)
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('activity_id', (string) $activity->getId())
                ->withParsedBody(['reason' => 'Trop vague.'])
        );
        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $stored = iterator_to_array($activities->filterBySession($session)->manualOrder());

        self::assertSame(202, $response->getStatusCode());
        self::assertSame('learning_activity_retry_pending', $json['object']);
        self::assertSame('Correction pending', $json['label']);
        self::assertCount(1, $stored);
    }

    private function request(WorkspaceEntity $workspace, UserEntity $user): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user);
    }
}
