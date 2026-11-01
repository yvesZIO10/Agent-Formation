<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Progression\Domain\Entities\CoachSessionFeedbackEntity;
use Progression\Domain\Repositories\CoachSessionFeedbackRepositoryInterface;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Progression\Domain\ValueObjects\CoachSessionFeedbackRating;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/sessions/[uuid:id]/feedback', method: RequestMethod::POST)]
class CreateCoachSessionFeedbackRequestHandler extends CoachEndpointApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private CoachSessionRepositoryInterface $sessions,
        private CoachSessionFeedbackRepositoryInterface $feedback,

        #[Inject('option.features.coach.is_enabled')]
        private bool $isCoachEnabled = true
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->denyUnlessCoachFeatureEnabled($this->isCoachEnabled);

        $this->validator->validateRequest($request, [
            'rating' => 'required|string|in:useful,too_easy,too_difficult,not_relevant',
            'difficulty' => 'sometimes|nullable|string|max:32',
            'relevance' => 'sometimes|nullable|string|max:32',
            'comment' => 'sometimes|nullable|string',
        ]);

        $session = $this->findCoachSession($request, $this->sessions, 'id', Permission::PROGRESSION_EDIT);
        $payload = (object) $request->getParsedBody();

        $feedback = new CoachSessionFeedbackEntity(
            $session,
            CoachSessionFeedbackRating::from((string) $payload->rating)
        );
        $feedback
            ->setDifficulty(property_exists($payload, 'difficulty') ? ($payload->difficulty ?: null) : null)
            ->setRelevance(property_exists($payload, 'relevance') ? ($payload->relevance ?: null) : null)
            ->setComment(property_exists($payload, 'comment') ? ($payload->comment ?: null) : null);

        $this->feedback->add($feedback)->flush();

        return new JsonResponse(['created' => true], StatusCode::CREATED);
    }
}
