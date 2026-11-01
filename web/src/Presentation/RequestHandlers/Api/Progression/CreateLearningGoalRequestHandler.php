<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Option\Infrastructure\OptionResolver;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\CoachProgramResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Progression\Application\Services\LearningGoalService;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Progression\Domain\ValueObjects\CoachingFrequency;
use Progression\Domain\ValueObjects\CoachingIntensity;
use Progression\Domain\ValueObjects\GoalStatus;
use Progression\Domain\ValueObjects\GoalType;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/programs', method: RequestMethod::POST)]
class CreateLearningGoalRequestHandler extends CoachEndpointApi implements RequestHandlerInterface
{
    private const ALLOWED_SOURCE_TYPES = [
        'ai_conversation',
        'task',
        'note',
        'project',
        'document',
    ];

    private const DEFAULT_SOURCE_TYPES = [
        'ai_conversation',
        'task',
        'note',
        'project',
        'document',
    ];

    private const WEEKDAYS = [
        'monday',
        'tuesday',
        'wednesday',
        'thursday',
        'friday',
        'saturday',
        'sunday',
    ];

    public function __construct(
        private Validator $validator,
        private LearningGoalService $service,
        private LearningGoalRepositoryInterface $goals,
        private OptionResolver $options,

        #[Inject('option.features.coach.is_enabled')]
        private bool $isCoachEnabled = true
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->denyUnlessCoachFeatureEnabled($this->isCoachEnabled);

        $this->validator->validateRequest($request, [
            'title' => 'required|string|max:255',
            'goal_type' => 'required|string|in:professional_english,job_skills,communication,project_management,productivity,leadership,sales,customer_success,strategy',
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

        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $this->denyUnlessProgressionGranted(Permission::PROGRESSION_EDIT, $request, $workspace);

        $payload = (object) $request->getParsedBody();

        if (trim((string) $payload->title) === '') {
            throw new ValidationException('Title is required.', 'title');
        }

        $goal = $this->service->create(
            $workspace,
            $user,
            $payload->title,
            GoalType::from((string) $payload->goal_type),
            false
        );

        $this->applyAdminDefaults($goal);
        $this->applyOptionalPayload($goal, $payload);
        $this->goals->flush();

        return new JsonResponse(new CoachProgramResource($goal), StatusCode::CREATED);
    }

    private function applyOptionalPayload($goal, object $payload): void
    {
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
    }

    private function applyAdminDefaults($goal): void
    {
        $frequency = $this->stringOption(
            'option.features.coach.default_frequency',
            CoachingFrequency::DAILY->value,
            array_map(static fn(CoachingFrequency $case): string => $case->value, CoachingFrequency::cases())
        );
        $goal->setFrequency(CoachingFrequency::from($frequency));

        $goal->setScheduleTime(
            $frequency === CoachingFrequency::MANUAL->value
                ? null
                : $this->scheduleTimeOption('option.features.coach.default_schedule_time', '09:00')
        );

        $goal->setScheduleDays($this->listOption(
            'option.features.coach.default_schedule_days',
            self::WEEKDAYS,
            ['monday', 'tuesday', 'wednesday', 'thursday', 'friday']
        ));

        $intensity = $this->stringOption(
            'option.features.coach.default_intensity',
            CoachingIntensity::STANDARD->value,
            array_map(static fn(CoachingIntensity $case): string => $case->value, CoachingIntensity::cases())
        );
        $goal->setIntensity(CoachingIntensity::from($intensity));

        $goal->setAllowedSourceTypes($this->listOption(
            'option.features.coach.default_allowed_source_types',
            self::ALLOWED_SOURCE_TYPES,
            self::DEFAULT_SOURCE_TYPES
        ));

        $goal->setNotificationsEnabled($this->booleanOption(
            'option.features.coach.default_notifications_enabled',
            true
        ));
    }

    /**
     * @param list<string> $allowed
     */
    private function stringOption(string $key, string $default, array $allowed): string
    {
        $value = $this->options->resolve($key);
        $value = is_string($value) ? $value : null;

        return $value !== null && in_array($value, $allowed, true) ? $value : $default;
    }

    private function scheduleTimeOption(string $key, string $default): string
    {
        $value = $this->options->resolve($key);
        $value = is_string($value) ? $value : null;

        return $value !== null && preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $value) === 1
            ? $value
            : $default;
    }

    /**
     * @param list<string> $allowed
     * @param list<string> $default
     * @return list<string>
     */
    private function listOption(string $key, array $allowed, array $default): array
    {
        $value = $this->options->resolve($key);
        if (!is_array($value)) {
            return $default;
        }

        $values = array_values(array_unique(array_filter(
            array_map(static fn(mixed $item): string => trim((string) $item), $value),
            static fn(string $item): bool => in_array($item, $allowed, true)
        )));

        return $values !== [] ? $values : $default;
    }

    private function booleanOption(string $key, bool $default): bool
    {
        $value = $this->options->resolve($key);

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }

        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 'on', 'yes'], true);
        }

        return $default;
    }
}
