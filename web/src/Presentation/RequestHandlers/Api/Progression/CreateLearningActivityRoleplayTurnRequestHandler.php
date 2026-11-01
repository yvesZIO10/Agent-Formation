<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Progression\Application\Services\CoachRoleplayService;
use Progression\Domain\Repositories\LearningActivityRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/activities/[uuid:activity_id]/roleplay-turns', method: RequestMethod::POST)]
class CreateLearningActivityRoleplayTurnRequestHandler extends CoachEndpointApi implements RequestHandlerInterface
{
    use FindsLearningActivity;

    public function __construct(
        private Validator $validator,
        private LearningActivityRepositoryInterface $activities,
        private CoachRoleplayService $roleplay,

        #[Inject('option.features.coach.is_enabled')]
        private bool $isCoachEnabled = true
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->denyUnlessCoachFeatureEnabled($this->isCoachEnabled);

        $this->validator->validateRequest($request, [
            'turns' => 'required|array',
        ]);

        $activity = $this->findLearningActivity($request, $this->activities, 'activity_id', Permission::PROGRESSION_EDIT);
        $payload = (object) $request->getParsedBody();
        $turns = $this->sanitizedTurns(is_array($payload->turns ?? null) ? $payload->turns : []);
        $message = $this->roleplay->reply($activity, $turns);

        return new JsonResponse([
            'object' => 'coach_roleplay_turn',
            'status' => $message === null ? 'unavailable' : 'ok',
            'message' => $message,
        ]);
    }

    /**
     * @param array<mixed> $turns
     * @return list<array{role:string,text:string}>
     */
    private function sanitizedTurns(array $turns): array
    {
        $sanitized = [];

        foreach ($turns as $turn) {
            if (!is_array($turn)) {
                continue;
            }

            $role = (string) ($turn['role'] ?? '');
            $text = trim((string) ($turn['text'] ?? ''));

            if (!in_array($role, ['user', 'assistant'], true) || $text === '') {
                continue;
            }

            $sanitized[] = ['role' => $role, 'text' => mb_substr($text, 0, 2000)];
        }

        return array_slice($sanitized, 0, 24);
    }
}
