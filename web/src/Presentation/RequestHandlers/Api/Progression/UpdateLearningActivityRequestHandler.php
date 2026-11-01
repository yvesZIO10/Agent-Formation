<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\LearningActivityResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Progression\Domain\Repositories\LearningActivityRepositoryInterface;
use Progression\Domain\ValueObjects\LearningActivityStatus;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/[uuid:activity_id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:activity_id]', method: RequestMethod::POST)]
class UpdateLearningActivityRequestHandler extends ProgressionActivitiesApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private LearningActivityRepositoryInterface $activities
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'status' => 'sometimes|string|in:ready,started,completed,needs_review,ignored,archived',
        ]);

        $activity = $this->findLearningActivity($request, $this->activities, 'activity_id', Permission::PROGRESSION_EDIT);
        $payload = (object) $request->getParsedBody();

        if (property_exists($payload, 'status') && $payload->status) {
            $target = LearningActivityStatus::from((string) $payload->status);

            if ($target === LearningActivityStatus::COMPLETED) {
                throw new ValidationException('Activities are completed by validated attempts.', 'status');
            }

            $activity->setStatus($target);
        }

        $this->activities->flush();

        return new JsonResponse(new LearningActivityResource($activity));
    }
}
