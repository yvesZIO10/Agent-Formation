<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Progression\ReadCoachSessionRequestHandler;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Entities\LearningMemoryCardEntity;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Progression\Domain\ValueObjects\LearningActivityType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryCoachSessionRepository;
use Tests\Support\InMemoryLearningActivityRepository;
use Tests\Support\InMemoryLearningMemoryCardRepository;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ReadCoachSessionRequestHandlerTest extends TestCase
{
    public function testReadsSessionWithActivitiesAndMemoryCards(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Mieux prioriser',
            GoalType::PROJECT_MANAGEMENT,
            CoachType::PROJECT
        );
        $session = new CoachSessionEntity($goal, 'Session Project Coach', 'learning_session.v2', [
            'content_source' => 'ai',
            'quality_status' => 'ai_validated',
            'prompt_payload' => [
                'source_snippets' => ['SOURCE_SNIPPET_MUST_STAY_SERVER_SIDE'],
                'feedback_context' => ['recent_ratings' => ['too_easy' => 1]],
            ],
            'activities' => [
                [
                    'id' => 'activity-1',
                    'type' => 'project_triage',
                    'title' => 'Triage projet',
                    'instruction' => 'Identifiez la priorite.',
                    'interaction_mode' => 'free_text',
                    'payload' => ['situation' => 'Le projet client est bloque.'],
                    'hidden_rubric' => ['criteria' => ['prioritization']],
                    'position' => 1,
                ],
            ],
        ]);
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
        $memoryCard = new LearningMemoryCardEntity(
            $goal,
            'Que verifier avant de prioriser ?',
            'Impact, risque, dependances.',
            'Projet client',
            $session,
            $activity
        );

        $response = (new ReadCoachSessionRequestHandler(
            (new InMemoryCoachSessionRepository())->add($session),
            (new InMemoryLearningActivityRepository())->add($activity),
            (new InMemoryLearningMemoryCardRepository())->add($memoryCard)
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('id', (string) $session->getId())
        );
        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('coach_session', $json['object']);
        self::assertArrayNotHasKey('content_source', $json['content']);
        self::assertArrayNotHasKey('quality_status', $json['content']);
        self::assertArrayNotHasKey('prompt_payload', $json['content']);
        self::assertArrayNotHasKey('activities', $json['content']);
        self::assertStringNotContainsString('SOURCE_SNIPPET_MUST_STAY_SERVER_SIDE', (string) $response->getBody());
        self::assertStringNotContainsString('prioritization', json_encode($json['content'], JSON_THROW_ON_ERROR));
        self::assertCount(1, $json['activities']);
        self::assertCount(1, $json['memory_cards']);
        self::assertArrayNotHasKey('hidden_rubric', $json['activities'][0]);
    }

    private function request(WorkspaceEntity $workspace, UserEntity $user): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user);
    }
}
