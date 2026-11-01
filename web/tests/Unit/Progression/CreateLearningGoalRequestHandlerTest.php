<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use Laminas\Diactoros\ServerRequest;
use Option\Infrastructure\OptionResolver;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Progression\CreateLearningGoalRequestHandler;
use Presentation\Validation\Validator;
use Progression\Application\Services\CoachTypeResolver;
use Progression\Application\Services\LearningGoalService;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\CoachingFrequency;
use Progression\Domain\ValueObjects\CoachingIntensity;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLearningGoalRepository;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class CreateLearningGoalRequestHandlerTest extends TestCase
{
    public function testAppliesAdminDefaultsWhenClientOmitsProgramChoices(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goals = new InMemoryLearningGoalRepository();
        $options = $this->createMock(OptionResolver::class);
        $options->method('resolve')->willReturnMap([
            ['option.features.coach.default_frequency', 'weekly'],
            ['option.features.coach.default_schedule_time', '08:30'],
            ['option.features.coach.default_schedule_days', ['monday']],
            ['option.features.coach.default_intensity', 'deep'],
            ['option.features.coach.default_allowed_source_types', ['document', 'note']],
            ['option.features.coach.default_notifications_enabled', 0],
        ]);
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        $response = (new CreateLearningGoalRequestHandler(
            $validator,
            new LearningGoalService($goals, new CoachTypeResolver()),
            $goals,
            $options
        ))->handle(
            $this->request($workspace, $user)->withParsedBody([
                'title' => 'Maîtriser mon anglais métier',
                'goal_type' => 'professional_english',
            ])
        );

        self::assertSame(201, $response->getStatusCode());

        $created = iterator_to_array($goals)[0] ?? null;
        self::assertInstanceOf(LearningGoalEntity::class, $created);
        self::assertSame(CoachingFrequency::WEEKLY, $created->getFrequency());
        self::assertSame('08:30', $created->getScheduleTime());
        self::assertSame(['monday'], $created->getScheduleDays());
        self::assertSame(CoachingIntensity::DEEP, $created->getIntensity());
        self::assertSame(['document', 'note'], $created->getAllowedSourceTypes());
        self::assertFalse($created->isNotificationsEnabled());
    }

    public function testClientChoicesOverrideAdminDefaults(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goals = new InMemoryLearningGoalRepository();
        $options = $this->createMock(OptionResolver::class);
        $options->method('resolve')->willReturnMap([
            ['option.features.coach.default_frequency', 'weekly'],
            ['option.features.coach.default_schedule_time', '08:30'],
            ['option.features.coach.default_schedule_days', ['monday']],
            ['option.features.coach.default_intensity', 'deep'],
            ['option.features.coach.default_allowed_source_types', ['document', 'note']],
            ['option.features.coach.default_notifications_enabled', false],
        ]);
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        $response = (new CreateLearningGoalRequestHandler(
            $validator,
            new LearningGoalService($goals, new CoachTypeResolver()),
            $goals,
            $options
        ))->handle(
            $this->request($workspace, $user)->withParsedBody([
                'title' => 'Booster ma productivité',
                'goal_type' => 'productivity',
                'frequency' => 'daily',
                'schedule_time' => '10:15',
                'schedule_days' => ['tuesday', 'thursday'],
                'intensity' => 'light',
                'allowed_source_types' => ['task', 'project'],
                'notifications_enabled' => true,
            ])
        );

        self::assertSame(201, $response->getStatusCode());

        $created = iterator_to_array($goals)[0] ?? null;
        self::assertInstanceOf(LearningGoalEntity::class, $created);
        self::assertSame(CoachingFrequency::DAILY, $created->getFrequency());
        self::assertSame('10:15', $created->getScheduleTime());
        self::assertSame(['tuesday', 'thursday'], $created->getScheduleDays());
        self::assertSame(CoachingIntensity::LIGHT, $created->getIntensity());
        self::assertSame(['task', 'project'], $created->getAllowedSourceTypes());
        self::assertTrue($created->isNotificationsEnabled());
    }

    private function request(WorkspaceEntity $workspace, UserEntity $user): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user);
    }
}
