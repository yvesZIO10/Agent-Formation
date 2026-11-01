<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use DateTime;
use DateTimeInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\CoachSessionResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Progression\Application\Services\CoachGenerationService;
use Progression\Application\Services\CoachPublicationPolicy;
use Progression\Domain\Exceptions\CoachGenerationUnavailableException;
use Progression\Domain\Exceptions\CoachSessionGenerationFailedException;
use Progression\Domain\Repositories\LearningActivityRepositoryInterface;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Progression\Domain\Repositories\LearningMemoryCardRepositoryInterface;
use Progression\Domain\ValueObjects\CoachGenerationReason;
use Progression\Domain\ValueObjects\CoachGenerationTrigger;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

#[Route(path: '/programs/[uuid:goal_id]/prepare', method: RequestMethod::POST)]
class GenerateCoachSessionRequestHandler extends CoachEndpointApi implements RequestHandlerInterface
{
    use FindsLearningGoal;

    public function __construct(
        private Validator $validator,
        private LearningGoalRepositoryInterface $goals,
        private LearningActivityRepositoryInterface $activities,
        private LearningMemoryCardRepositoryInterface $memoryCards,
        private CoachGenerationService $generation,
        private CoachPublicationPolicy $publicationPolicy,
        private ?LoggerInterface $logger = null,

        #[Inject('option.features.coach.is_enabled')]
        private bool $isCoachEnabled = true
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->denyUnlessCoachFeatureEnabled($this->isCoachEnabled);

        $this->validator->validateRequest($request, [
            'source_period_start' => 'sometimes|nullable|string',
            'source_period_end' => 'sometimes|nullable|string',
            'trigger' => 'sometimes|string|in:onboarding,manual,scheduled',
        ]);

        $goal = $this->findLearningGoal($request, $this->goals, 'goal_id', Permission::PROGRESSION_EDIT);
        $payload = (object) $request->getParsedBody();
        $periodStart = $this->date(
            property_exists($payload, 'source_period_start') ? $payload->source_period_start : null,
            'source_period_start'
        );
        $periodEnd = $this->date(
            property_exists($payload, 'source_period_end') ? $payload->source_period_end : null,
            'source_period_end'
        );
        $trigger = property_exists($payload, 'trigger') && is_string($payload->trigger)
            ? CoachGenerationTrigger::from($payload->trigger)
            : CoachGenerationTrigger::MANUAL;

        try {
            $session = $this->generation->generate($goal, $periodStart, $periodEnd, $trigger);
        } catch (CoachGenerationUnavailableException $th) {
            $status = $th->reason() === 'monthly_cost_cap_reached'
                ? StatusCode::TOO_MANY_REQUESTS
                : StatusCode::FORBIDDEN;

            return new JsonResponse([
                'object' => 'coach_generation_error',
                'reason' => $th->reason(),
                'message' => $th->reason() === 'monthly_cost_cap_reached'
                    ? __('Coach’s monthly budget has been reached.')
                    : __('Coach isn’t available on this plan.'),
            ], $status);
        } catch (CoachSessionGenerationFailedException $th) {
            if (in_array($th->reason(), [CoachGenerationReason::INSUFFICIENT_SOURCES, CoachGenerationReason::QUALITY_REJECTED], true)) {
                $diagnostics = $th->diagnostics();

                return new JsonResponse([
                    'object' => 'coach_generation_state',
                    'status' => 'blocked',
                    'reason' => $th->reason()->value,
                    'message' => $this->blockedMessage($th->reason(), $diagnostics),
                    'stage' => $diagnostics['stage'] ?? null,
                    'failure_code' => $diagnostics['failure_code'] ?? null,
                    'evidence_count' => $diagnostics['evidence_count'] ?? 0,
                    'source_count' => $diagnostics['source_count'] ?? 0,
                    'context_status' => $diagnostics['context_status'] ?? null,
                    'retry_count' => [
                        'planner' => $diagnostics['planner_retry_count'] ?? 0,
                        'session' => $diagnostics['session_retry_count'] ?? 0,
                    ],
                ], StatusCode::UNPROCESSABLE_ENTITY);
            }

            return new JsonResponse([
                'object' => 'coach_generation_error',
                'reason' => $th->reason()->value,
                'message' => $this->providerMessage(),
                'stage' => $th->diagnostics()['stage'] ?? null,
                'failure_code' => $th->diagnostics()['failure_code'] ?? CoachGenerationReason::PROVIDER_UNAVAILABLE->value,
            ], StatusCode::SERVICE_UNAVAILABLE);
        } catch (Throwable $th) {
            $this->logger?->error('Manual coach session generation failed.', [
                'goal_id' => (string) $goal->getId(),
                'error' => $th::class,
                'message' => $th->getMessage(),
            ]);

            return new JsonResponse([
                'object' => 'coach_generation_error',
                'reason' => CoachGenerationReason::UNEXPECTED_ERROR->value,
                'message' => $this->providerMessage(),
            ], StatusCode::SERVICE_UNAVAILABLE);
        }

        if (!$this->publicationPolicy->isPublishable($session)) {
            return new JsonResponse([
                'object' => 'coach_generation_state',
                'status' => 'blocked',
                'reason' => $this->publicationPolicy->blockedReason($session),
                'message' => $this->blockedMessage(CoachGenerationReason::QUALITY_REJECTED),
            ], StatusCode::UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(
            new CoachSessionResource(
                $session,
                activities: $this->activities->filterBySession($session)->manualOrder(),
                memoryCards: $this->memoryCards->filterBySession($session)->nextReviewFirst()
            ),
            StatusCode::CREATED
        );
    }

    /**
     * @param array<string,mixed> $diagnostics
     */
    private function blockedMessage(CoachGenerationReason $reason, array $diagnostics = []): string
    {
        if ($reason === CoachGenerationReason::INSUFFICIENT_SOURCES) {
            return __('I can’t find a usable source for this program yet.');
        }

        if ((int) ($diagnostics['source_count'] ?? 0) >= 5 || in_array($diagnostics['context_status'] ?? null, ['usable', 'strong'], true)) {
            return __('I found sources, but I need to strengthen the session. Try again.');
        }

        return __('I found sources, but the session isn’t reliable enough yet.');
    }

    private function providerMessage(): string
    {
        return __('The session couldn’t be prepared right now. You can try again.');
    }

    private function date(mixed $value, string $field): ?DateTimeInterface
    {
        if (is_string($value)) {
            $value = trim($value);
        }

        if ($value === null || $value === '') {
            return null;
        }

        try {
            if (is_numeric($value)) {
                return new DateTime('@' . (string) (int) $value);
            }

            return new DateTime((string) $value);
        } catch (Throwable $th) {
            throw new ValidationException('Invalid date.', $field, previous: $th);
        }
    }
}
