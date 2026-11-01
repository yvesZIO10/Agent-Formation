<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Progression\CreateLearningActivityAttemptRequestHandler;
use Presentation\Validation\Validator;
use Progression\Application\Services\ActivityEvaluationContractValidator;
use Progression\Application\Services\ActivityEvaluator;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Progression\Domain\ValueObjects\LearningActivityType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLearningActivityAttemptRepository;
use Tests\Support\InMemoryLearningActivityRepository;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class CreateLearningActivityAttemptRequestHandlerTest extends TestCase
{
    public function testCreatesAttemptForAuthorizedActivity(): void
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
        $attempts = new InMemoryLearningActivityAttemptRepository();
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        $response = (new CreateLearningActivityAttemptRequestHandler(
            $validator,
            $activities,
            new ActivityEvaluator(new ActivityEvaluationContractValidator(), $attempts)
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('activity_id', (string) $activity->getId())
                ->withParsedBody([
                    'answer_text' => 'Je traite le risque client, je nomme le responsable et je fixe une prochaine action mesurable.',
                ])
        );

        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(202, $response->getStatusCode());
        self::assertSame('learning_activity_attempt', $json['object']);
        self::assertSame((string) $activity->getId(), $json['activity_id']);
        self::assertSame('pending', $json['evaluation_status']);
        self::assertNull($json['evaluation']);
        self::assertNull($json['score']);
        self::assertNull($json['verdict']);
        self::assertSame(1, $attempts->filterByActivity($activity)->count());

        foreach ($attempts->filterByActivity($activity) as $attempt) {
            self::assertSame('activity_evaluation.v1', $attempt->getEvaluationJson()['schema_version']);
        }
    }

    public function testSerializesStructuredDragSortAttempt(): void
    {
        [$activity, $activities, $attempts, $validator] = $this->fixture('drag_sort');

        $response = (new CreateLearningActivityAttemptRequestHandler(
            $validator,
            $activities,
            new ActivityEvaluator(new ActivityEvaluationContractValidator(), $attempts)
        ))->handle(
            $this->request($activity->getWorkspace(), $activity->getUser())
                ->withAttribute('activity_id', (string) $activity->getId())
                ->withParsedBody(['ordered_item_ids' => ['client', 'budget']])
        );

        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['client', 'budget'], $json['answer_json']['ordered_item_ids']);

        foreach ($attempts->filterByActivity($activity) as $attempt) {
            self::assertSame(['client', 'budget'], $attempt->getAnswerJson()['ordered_item_ids']);
        }
    }

    public function testSerializesMatchingAttemptWithExplicitPairs(): void
    {
        [$activity, $activities, $attempts, $validator] = $this->fixture('matching_cards');

        $response = (new CreateLearningActivityAttemptRequestHandler(
            $validator,
            $activities,
            new ActivityEvaluator(new ActivityEvaluationContractValidator(), $attempts)
        ))->handle(
            $this->request($activity->getWorkspace(), $activity->getUser())
                ->withAttribute('activity_id', (string) $activity->getId())
                ->withParsedBody([
                    'matches' => ['client' => 'urgent', 'budget' => 'later'],
                    'matched_pairs' => [
                        ['left_id' => 'client', 'right_id' => 'urgent'],
                        ['left_id' => 'budget', 'right_id' => 'later'],
                    ],
                ])
        );

        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['client' => 'urgent', 'budget' => 'later'], $json['answer_json']['matches']);
        self::assertSame([
            ['left_id' => 'client', 'right_id' => 'urgent'],
            ['left_id' => 'budget', 'right_id' => 'later'],
        ], $json['answer_json']['matched_pairs']);
        self::assertSame(1, $attempts->filterByActivity($activity)->count());
    }

    public function testAcceptsMatchingAttemptWithNumericContractIds(): void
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
            'Associer les notions',
            'Associez les notions.',
            'matching_cards',
            [
                'situation' => 'Le projet client est bloque.',
                'interaction_payload' => [
                    'left' => [
                        ['id' => 1, 'label' => 'Charte graphique'],
                        ['id' => 2, 'label' => 'Programme ambassadeurs'],
                    ],
                    'right' => [
                        ['id' => 10, 'label' => 'Graphic charter'],
                        ['id' => 20, 'label' => 'Ambassador program'],
                    ],
                ],
            ],
            ['criteria' => ['vocabulary']],
            1
        );
        $activities = (new InMemoryLearningActivityRepository())->add($activity);
        $attempts = new InMemoryLearningActivityAttemptRepository();
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        $response = (new CreateLearningActivityAttemptRequestHandler(
            $validator,
            $activities,
            new ActivityEvaluator(new ActivityEvaluationContractValidator(), $attempts)
        ))->handle(
            $this->request($workspace, $user)
                ->withAttribute('activity_id', (string) $activity->getId())
                ->withParsedBody([
                    'matched_pairs' => [
                        ['left_id' => 1, 'right_id' => 10],
                        ['left_id' => 2, 'right_id' => 20],
                    ],
                ])
        );

        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(202, $response->getStatusCode());
        self::assertSame([
            ['left_id' => 1, 'right_id' => 10],
            ['left_id' => 2, 'right_id' => 20],
        ], $json['answer_json']['matched_pairs']);
        self::assertSame(1, $attempts->filterByActivity($activity)->count());
    }

    public function testSerializesCheckboxAttemptWithExplanation(): void
    {
        [$activity, $activities, $attempts, $validator] = $this->fixture('checkbox_list');

        $response = (new CreateLearningActivityAttemptRequestHandler(
            $validator,
            $activities,
            new ActivityEvaluator(new ActivityEvaluationContractValidator(), $attempts)
        ))->handle(
            $this->request($activity->getWorkspace(), $activity->getUser())
                ->withAttribute('activity_id', (string) $activity->getId())
                ->withParsedBody([
                    'selected_option_ids' => ['risk', 'owner'],
                    'explanation' => 'Le risque doit etre traite avant tout.',
                ])
        );

        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['risk', 'owner'], $json['answer_json']['selected_option_ids']);
        self::assertSame('Le risque doit etre traite avant tout.', $json['answer_json']['explanation']);
    }

    public function testVoiceAttemptWithTranscriptIsAcceptedAsText(): void
    {
        [$activity, $activities, $attempts, $validator] = $this->fixture('voice_answer');

        $response = (new CreateLearningActivityAttemptRequestHandler(
            $validator,
            $activities,
            new ActivityEvaluator(new ActivityEvaluationContractValidator(), $attempts)
        ))->handle(
            $this->request($activity->getWorkspace(), $activity->getUser())
                ->withAttribute('activity_id', (string) $activity->getId())
                ->withParsedBody([
                    'transcript' => 'Je propose de prioriser le retour client avant l arbitrage budget.',
                ])
        );

        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('Je propose de prioriser le retour client avant l arbitrage budget.', $json['answer_text']);
        self::assertSame('Je propose de prioriser le retour client avant l arbitrage budget.', $json['answer_json']['transcript']);
    }

    public function testVoiceAttemptWithoutAudioButWithTextIsAccepted(): void
    {
        [$activity, $activities, $attempts, $validator] = $this->fixture('voice_answer');

        $response = (new CreateLearningActivityAttemptRequestHandler(
            $validator,
            $activities,
            new ActivityEvaluator(new ActivityEvaluationContractValidator(), $attempts)
        ))->handle(
            $this->request($activity->getWorkspace(), $activity->getUser())
                ->withAttribute('activity_id', (string) $activity->getId())
                ->withParsedBody(['text' => 'Reponse texte de secours, la voix est indisponible.'])
        );

        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('Reponse texte de secours, la voix est indisponible.', $json['answer_text']);
        self::assertSame(1, $attempts->filterByActivity($activity)->count());
    }

    public function testAudioOnlyAttemptStaysPendingWithoutFabricatedScore(): void
    {
        [$activity, $activities, $attempts, $validator] = $this->fixture('voice_answer');

        $response = (new CreateLearningActivityAttemptRequestHandler(
            $validator,
            $activities,
            new ActivityEvaluator(new ActivityEvaluationContractValidator(), $attempts)
        ))->handle(
            $this->request($activity->getWorkspace(), $activity->getUser())
                ->withAttribute('activity_id', (string) $activity->getId())
                ->withParsedBody(['audio_url' => 'https://example.test/audio/answer.webm'])
        );

        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(202, $response->getStatusCode());
        self::assertSame('pending', $json['evaluation_status']);
        self::assertNull($json['score']);
        self::assertNull($json['verdict']);
    }

    public function testRejectsUnknownOptionId(): void
    {
        [$activity, $activities, $attempts, $validator] = $this->fixture('multiple_choice');

        $response = (new CreateLearningActivityAttemptRequestHandler(
            $validator,
            $activities,
            new ActivityEvaluator(new ActivityEvaluationContractValidator(), $attempts)
        ))->handle(
            $this->request($activity->getWorkspace(), $activity->getUser())
                ->withAttribute('activity_id', (string) $activity->getId())
                ->withParsedBody(['selected_option_ids' => ['ghost']])
        );
        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('coach_activity_attempt_invalid', $json['object']);
        self::assertSame('unknown_option_id', $json['reason']);
        self::assertSame(0, $attempts->filterByActivity($activity)->count());
    }

    public function testRejectsDuplicateMatchingCard(): void
    {
        [$activity, $activities, $attempts, $validator] = $this->fixture('matching_cards');

        $response = (new CreateLearningActivityAttemptRequestHandler(
            $validator,
            $activities,
            new ActivityEvaluator(new ActivityEvaluationContractValidator(), $attempts)
        ))->handle(
            $this->request($activity->getWorkspace(), $activity->getUser())
                ->withAttribute('activity_id', (string) $activity->getId())
                ->withParsedBody(['matches' => ['client' => 'urgent', 'budget' => 'urgent']])
        );
        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('duplicate_answer_id', $json['reason']);
        self::assertSame(0, $attempts->filterByActivity($activity)->count());
    }

    public function testRejectsMissingDecisionMatrixCell(): void
    {
        [$activity, $activities, $attempts, $validator] = $this->fixture('decision_matrix');

        $response = (new CreateLearningActivityAttemptRequestHandler(
            $validator,
            $activities,
            new ActivityEvaluator(new ActivityEvaluationContractValidator(), $attempts)
        ))->handle(
            $this->request($activity->getWorkspace(), $activity->getUser())
                ->withAttribute('activity_id', (string) $activity->getId())
                ->withParsedBody(['matrix_scores' => ['client' => ['impact' => 4]]])
        );
        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('invalid_matrix_score', $json['reason']);
        self::assertSame(0, $attempts->filterByActivity($activity)->count());
    }

    public function testRejectsConversationWithoutUserTurn(): void
    {
        [$activity, $activities, $attempts, $validator] = $this->fixture('conversation_roleplay');

        $response = (new CreateLearningActivityAttemptRequestHandler(
            $validator,
            $activities,
            new ActivityEvaluator(new ActivityEvaluationContractValidator(), $attempts)
        ))->handle(
            $this->request($activity->getWorkspace(), $activity->getUser())
                ->withAttribute('activity_id', (string) $activity->getId())
                ->withParsedBody(['conversation_turns' => [
                    ['role' => 'assistant', 'text' => 'Bonjour, quel est le point de blocage ?'],
                ]])
        );
        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('missing_user_turn', $json['reason']);
        self::assertSame(0, $attempts->filterByActivity($activity)->count());
    }

    public function testRejectsEmptyVoiceAttempt(): void
    {
        [$activity, $activities, $attempts, $validator] = $this->fixture('voice_answer');

        $response = (new CreateLearningActivityAttemptRequestHandler(
            $validator,
            $activities,
            new ActivityEvaluator(new ActivityEvaluationContractValidator(), $attempts)
        ))->handle(
            $this->request($activity->getWorkspace(), $activity->getUser())
                ->withAttribute('activity_id', (string) $activity->getId())
                ->withParsedBody([])
        );
        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('missing_voice_answer', $json['reason']);
        self::assertSame(0, $attempts->filterByActivity($activity)->count());
    }

    /**
     * @return array{0:LearningActivityEntity,1:InMemoryLearningActivityRepository,2:InMemoryLearningActivityAttemptRepository,3:Validator}
     */
    private function fixture(string $interactionMode): array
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
            $interactionMode,
            $this->activityPayload($interactionMode),
            ['criteria' => ['prioritization']],
            1
        );
        $activities = (new InMemoryLearningActivityRepository())->add($activity);
        $attempts = new InMemoryLearningActivityAttemptRepository();
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        return [$activity, $activities, $attempts, $validator];
    }

    /**
     * @return array<string,mixed>
     */
    private function activityPayload(string $interactionMode): array
    {
        $options = [
            ['id' => 'risk', 'label' => 'Traiter le risque client'],
            ['id' => 'owner', 'label' => 'Nommer le responsable'],
            ['id' => 'budget', 'label' => 'Arbitrer le budget'],
        ];
        $items = [
            ['id' => 'client', 'label' => 'Retour client'],
            ['id' => 'budget', 'label' => 'Arbitrage budget'],
        ];

        return [
            'situation' => 'Le projet client est bloque.',
            'interaction_payload' => match ($interactionMode) {
                'multiple_choice' => [
                    'question' => 'Quelle action prioriser ?',
                    'options' => $options,
                    'allow_explanation' => true,
                ],
                'checkbox_list' => [
                    'question' => 'Quels leviers activer ?',
                    'options' => $options,
                    'min_selected' => 2,
                ],
                'drag_sort' => [
                    'instruction' => 'Classe les actions.',
                    'items' => $items,
                ],
                'matching_cards' => [
                    'left' => $items,
                    'right' => [
                        ['id' => 'urgent', 'label' => 'Urgent'],
                        ['id' => 'later', 'label' => 'Plus tard'],
                    ],
                ],
                'decision_matrix' => [
                    'items' => $items,
                    'axes' => [
                        ['id' => 'impact', 'label' => 'Impact', 'scale' => 5],
                        ['id' => 'effort', 'label' => 'Effort', 'scale' => 5],
                    ],
                ],
                'voice_answer' => [
                    'prompt' => 'Explique ta priorite a voix haute.',
                    'transcript_enabled' => true,
                    'text_fallback' => true,
                ],
                'conversation_roleplay' => [
                    'scenario' => 'Clarifier le blocage projet.',
                    'assistant_role' => 'Client',
                    'user_role' => 'Chef de projet',
                    'opening_message' => 'Bonjour, quel est le point de blocage ?',
                    'max_turns' => 2,
                    'voice_enabled' => true,
                    'text_enabled' => true,
                ],
                default => [
                    'placeholder' => 'Redige ta reponse...',
                    'min_length' => 10,
                    'max_length' => 1200,
                ],
            },
        ];
    }

    private function request(WorkspaceEntity $workspace, UserEntity $user): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user);
    }
}
