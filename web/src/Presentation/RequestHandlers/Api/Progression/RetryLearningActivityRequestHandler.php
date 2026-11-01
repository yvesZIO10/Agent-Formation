<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\LearningActivityResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Progression\Application\Services\AdaptiveRemediationService;
use Progression\Domain\Repositories\LearningActivityRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/[uuid:activity_id]/retry', method: RequestMethod::POST)]
class RetryLearningActivityRequestHandler extends ProgressionActivitiesApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private LearningActivityRepositoryInterface $activities,
        private AdaptiveRemediationService $remediationService
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'reason' => 'sometimes|nullable|string|max:500',
        ]);

        $activity = $this->findLearningActivity($request, $this->activities, 'activity_id', Permission::PROGRESSION_EDIT);
        $payload = (object) $request->getParsedBody();
        $remediation = $this->remediationService->createRetry(
            $activity,
            property_exists($payload, 'reason') ? $payload->reason : null
        );

        if ($remediation === null) {
            return new JsonResponse([
                'object' => 'learning_activity_retry_pending',
                'status' => 'pending',
                'label' => __('Correction pending'),
                'message' => __('The correction isn’t ready yet. I’d rather not give you a rough answer.'),
            ], StatusCode::ACCEPTED);
        }

        return new JsonResponse(new LearningActivityResource($remediation), StatusCode::CREATED);
    }
}
