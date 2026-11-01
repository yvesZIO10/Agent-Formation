<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\CoachProgramResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Progression\Application\Services\CoachTypeResolver;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Progression\Domain\ValueObjects\CoachingFrequency;
use Progression\Domain\ValueObjects\CoachingIntensity;
use Progression\Domain\ValueObjects\GoalStatus;
use Progression\Domain\ValueObjects\GoalType;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/programs/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/programs/[uuid:id]', method: RequestMethod::POST)]
class UpdateLearningGoalRequestHandler extends CoachEndpointApi implements RequestHandlerInterface
{
    use FindsLearningGoal;

    public function __construct(
        private Validator $validator,
        private LearningGoalRepositoryInterface $goals,
        private CoachTypeResolver $coachTypeResolver,

        #[Inject('option.features.coach.is_enabled')]
        private bool $isCoachEnabled = true
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->denyUnlessCoachFeatureEnabled($this->isCoachEnabled);

        $this->validator->validateRequest($request, [
            'title' => 'sometimes|string|max:255',
            'goal_type' => 'sometimes|string|in:professional_english,job_skills,communication,project_management,productivity,leadership,sales,customer_success,strategy',
            'job_title' => 'sometimes|nullable|string|max:255',
            'responsibilities' => 'sometimes|nullable|string',
            'current_level' => 'sometimes|nullable|string|max:120',
            'desired_outcome' => 'sometimes|nullable|string',
            'frequency' => 'sometimes|string|in:manual,daily,selected_days,weekly',
            'schedule_time' => ['sometimes', 'nullable', 'string', 'regex:/^([01][0-9]|2[0-3]):[0-5][0-9](:[0-5][0-9])?$/'],
            'schedule_days' => 'sometimes|array',
            'schedule_days.*' => 'string|in:monday,tuesday,wednesday,thursday,friday,saturday,sunday',
            'intensity' => 'sometimes|string|in:light,standard,deep',
            'allowed_source_types' => 'sometimes|array',
            'allowed_source_types.*' => 'string|in:ai_conversation,task,note,project,message,document,work_folder',
            'excluded_project_ids' => 'sometimes|array',
            'excluded_project_ids.*' => 'string|max:36',
            'status' => 'sometimes|string|in:active,paused,archived',
            'notifications_enabled' => 'sometimes|boolean',
        ]);

        $goal = $this->findLearningGoal($request, $this->goals, 'id', Permission::PROGRESSION_EDIT);
        $payload = (object) $request->getParsedBody();

        if (property_exists($payload, 'title') && $payload->title) {
            if (trim((string) $payload->title) === '') {
                throw new ValidationException('Title is required.', 'title');
            }

            $goal->setTitle($payload->title);
        }

        if (property_exists($payload, 'goal_type') && $payload->goal_type) {
            $goalType = GoalType::from((string) $payload->goal_type);
            $coachType = $this->coachTypeResolver->resolve($goalType);
            $goal->setGoalType($goalType)->setCoachType($coachType);
        }

        if (property_exists($payload, 'job_title')) {
            $goal->setJobTitle($payload->job_title ?: null);
        }

        if (property_exists($payload, 'responsibilities')) {
            $goal->setResponsibilities($payload->responsibilities ?: null);
        }

        if (property_exists($payload, 'current_level')) {
            $goal->setCurrentLevel($payload->current_level ?: null);
        }

        if (property_exists($payload, 'desired_outcome')) {
            $goal->setDesiredOutcome($payload->desired_outcome ?: null);
        }

        if (property_exists($payload, 'frequency') && $payload->frequency) {
            $goal->setFrequency(CoachingFrequency::from((string) $payload->frequency));
        }

        if (property_exists($payload, 'schedule_time')) {
            $goal->setScheduleTime($payload->schedule_time ?: null);
        }

        if (property_exists($payload, 'schedule_days')) {
            $goal->setScheduleDays(is_array($payload->schedule_days) ? $payload->schedule_days : null);
        }

        if (property_exists($payload, 'intensity') && $payload->intensity) {
            $goal->setIntensity(CoachingIntensity::from((string) $payload->intensity));
        }

        if (property_exists($payload, 'allowed_source_types')) {
            $goal->setAllowedSourceTypes(is_array($payload->allowed_source_types) ? $payload->allowed_source_types : null);
        }

        if (property_exists($payload, 'excluded_project_ids')) {
            $goal->setExcludedProjectIds(is_array($payload->excluded_project_ids) ? $payload->excluded_project_ids : null);
        }

        if (property_exists($payload, 'status') && $payload->status) {
            $goal->setStatus(GoalStatus::from((string) $payload->status));
        }

        if (property_exists($payload, 'notifications_enabled')) {
            $goal->setNotificationsEnabled((bool) $payload->notifications_enabled);
        }

        $this->goals->flush();

        return new JsonResponse(new CoachProgramResource($goal));
    }
}
