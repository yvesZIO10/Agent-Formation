<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Progression\ReviewLearningMemoryCardRequestHandler;
use Presentation\Validation\Validator;
use Progression\Application\Services\MemoryCardService;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Entities\LearningMemoryCardEntity;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLearningMemoryCardRepository;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ReviewLearningMemoryCardRequestHandlerTest extends TestCase
{
    public function testReviewsAuthorizedMemoryCard(): void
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
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        $response = (new ReviewLearningMemoryCardRequestHandler(
            $validator,
            $repo,
            new MemoryCardService($repo)
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('card_id', (string) $card->getId())
                ->withParsedBody(['mastery_score' => 92])
        );

        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('learning_memory_card', $json['object']);
        self::assertSame(92, $json['mastery_score']);
        self::assertNotNull($json['next_review_at']);
        self::assertNotNull($json['last_reviewed_at']);
    }

    private function request(WorkspaceEntity $workspace, UserEntity $user): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user);
    }
}
