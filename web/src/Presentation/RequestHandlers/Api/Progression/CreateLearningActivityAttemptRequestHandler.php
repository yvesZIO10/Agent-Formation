<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\LearningActivityAttemptResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Progression\Application\Services\ActivityEvaluator;
use Progression\Application\Services\LearningInteractionAttemptValidationException;
use Progression\Application\Services\LearningInteractionAttemptValidator;
use Progression\Domain\Repositories\LearningActivityRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/activities/[uuid:activity_id]/attempts', method: RequestMethod::POST)]
class CreateLearningActivityAttemptRequestHandler extends CoachEndpointApi implements RequestHandlerInterface
{
    use FindsLearningActivity;

    public function __construct(
        private Validator $validator,
        private LearningActivityRepositoryInterface $activities,
        private ActivityEvaluator $evaluator,
        private ?LearningInteractionAttemptValidator $attemptValidator = null,

        #[Inject('option.features.coach.is_enabled')]
        private bool $isCoachEnabled = true
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->denyUnlessCoachFeatureEnabled($this->isCoachEnabled);

        $this->validator->validateRequest($request, [
            'answer_text' => 'sometimes|nullable|string',
            'answer_json' => 'sometimes|nullable|array',
            'text' => 'sometimes|nullable|string',
            'explanation' => 'sometimes|nullable|string',
            'selected_option_ids' => 'sometimes|nullable|array',
            'ordered_item_ids' => 'sometimes|nullable|array',
            'matches' => 'sometimes|nullable|array',
            'matched_pairs' => 'sometimes|nullable|array',
            'matrix_scores' => 'sometimes|nullable|array',
            'audio_url' => 'sometimes|nullable|string',
            'audio_blob_id' => 'sometimes|nullable|string',
            'transcript' => 'sometimes|nullable|string',
            'conversation_turns' => 'sometimes|nullable|array',
        ]);

        $activity = $this->findLearningActivity($request, $this->activities, 'activity_id', Permission::PROGRESSION_EDIT);
        $payload = (object) $request->getParsedBody();
        $answerText = $this->answerText($payload);
        $answerJson = $this->answerJson($payload);

        try {
            ($this->attemptValidator ?? new LearningInteractionAttemptValidator())->validate(
                $activity,
                $answerText,
                $answerJson
            );
        } catch (LearningInteractionAttemptValidationException $th) {
            return new JsonResponse([
                'object' => 'coach_activity_attempt_invalid',
                'reason' => $th->reason(),
                'field' => $th->field(),
                'message' => $th->publicMessage(),
            ], StatusCode::UNPROCESSABLE_ENTITY);
        }

        $attempt = $this->evaluator->submit(
            $activity,
            $answerText,
            $answerJson
        );

        $resource = new LearningActivityAttemptResource($attempt);

        return new JsonResponse(
            $resource,
            $resource->jsonSerialize()['evaluation_status'] === 'pending'
                ? StatusCode::ACCEPTED
                : StatusCode::CREATED
        );
    }

    /**
     * The evaluator works on text: voice transcripts and free-form text are
     * promoted to answer_text when no explicit answer_text is provided.
     */
    private function answerText(object $payload): ?string
    {
        foreach (['answer_text', 'text', 'transcript'] as $key) {
            if (
                property_exists($payload, $key)
                && is_string($payload->{$key})
                && trim($payload->{$key}) !== ''
            ) {
                return $payload->{$key};
            }
        }

        return null;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function answerJson(object $payload): ?array
    {
        $json = property_exists($payload, 'answer_json') && is_array($payload->answer_json)
            ? $payload->answer_json
            : [];

        foreach ([
            'selected_option_ids',
            'ordered_item_ids',
            'matches',
            'matched_pairs',
            'matrix_scores',
            'conversation_turns',
        ] as $key) {
            if (property_exists($payload, $key) && is_array($payload->{$key}) && $payload->{$key} !== []) {
                $json[$key] = $payload->{$key};
            }
        }

        foreach (['text', 'explanation', 'audio_url', 'audio_blob_id', 'transcript'] as $key) {
            if (
                property_exists($payload, $key)
                && is_string($payload->{$key})
                && trim($payload->{$key}) !== ''
            ) {
                $json[$key] = trim($payload->{$key});
            }
        }

        return $json === [] ? null : $json;
    }
}
