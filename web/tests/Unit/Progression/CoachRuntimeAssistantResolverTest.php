<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use Ai\Domain\ValueObjects\Visibility;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use Assistant\Domain\ValueObjects\Name;
use Assistant\Domain\ValueObjects\Status;
use Option\Application\Commands\SaveOptionCommand;
use Option\Infrastructure\OptionResolver;
use PHPUnit\Framework\TestCase;
use Progression\Application\Services\CoachLlmModelResolver;
use Progression\Application\Services\CoachRuntimeAssistantResolver;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;

final class CoachRuntimeAssistantResolverTest extends TestCase
{
    public function testItCreatesPrivateSystemRuntimeAssistantWhenMissing(): void
    {
        $repo = $this->createMock(AssistantRepositoryInterface::class);
        $options = $this->createMock(OptionResolver::class);
        $dispatcher = $this->createMock(Dispatcher::class);
        $models = $this->createMock(CoachLlmModelResolver::class);

        $options->method('resolve')->willReturn(null);
        $models->method('resolve')->with(CoachLlmModelResolver::PURPOSE_COACHING)->willReturn('coach-model');

        $repo->expects(self::once())
            ->method('add')
            ->with(self::callback(function (AssistantEntity $assistant): bool {
                return $assistant->getWorkspace() === null
                    && $assistant->getUser() === null
                    && $assistant->getVisibility() === Visibility::PRIVATE
                    && $assistant->getStatus() === Status::ACTIVE
                    && $assistant->getName()->value === CoachRuntimeAssistantResolver::DEFAULT_NAME
                    && $assistant->getModel()->value === 'coach-model';
            }))
            ->willReturnSelf();
        $repo->expects(self::once())->method('flush');

        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(SaveOptionCommand::class));

        $assistant = (new CoachRuntimeAssistantResolver($repo, $options, $dispatcher, $models))->resolve();

        self::assertInstanceOf(AssistantEntity::class, $assistant);
        self::assertSame(Visibility::PRIVATE, $assistant->getVisibility());
        self::assertSame(Status::ACTIVE, $assistant->getStatus());
        self::assertNull($assistant->getWorkspace());
        self::assertNull($assistant->getUser());
    }

    public function testItDoesNotUsePublicAssistantAsRuntime(): void
    {
        $badAssistant = new AssistantEntity(new Name('Public assistant'));
        $badAssistant->setVisibility(Visibility::PUBLIC);

        $repo = $this->createMock(AssistantRepositoryInterface::class);
        $options = $this->createMock(OptionResolver::class);
        $dispatcher = $this->createMock(Dispatcher::class);
        $models = $this->createMock(CoachLlmModelResolver::class);

        $options->method('resolve')->willReturnMap([
            [CoachRuntimeAssistantResolver::OPTION_ENABLED, true],
            [CoachRuntimeAssistantResolver::OPTION_ID, (string) new Id()],
        ]);
        $models->method('resolve')->willReturn('coach-model');
        $repo->method('ofId')->willReturn($badAssistant);

        $repo->expects(self::once())
            ->method('add')
            ->with(self::callback(
                static fn(AssistantEntity $assistant): bool => $assistant !== $badAssistant
                    && $assistant->getVisibility() === Visibility::PRIVATE
            ))
            ->willReturnSelf();
        $repo->expects(self::once())->method('flush');
        $dispatcher->expects(self::once())->method('dispatch')->with(self::isInstanceOf(SaveOptionCommand::class));

        $assistant = (new CoachRuntimeAssistantResolver($repo, $options, $dispatcher, $models))->resolve();

        self::assertNotSame($badAssistant, $assistant);
        self::assertSame(Visibility::PRIVATE, $assistant?->getVisibility());
    }

    public function testItPreservesExistingFeatureOptionsWhenPersistingRuntimeId(): void
    {
        $repo = $this->createMock(AssistantRepositoryInterface::class);
        $options = $this->createMock(OptionResolver::class);
        $dispatcher = $this->createMock(Dispatcher::class);
        $models = $this->createMock(CoachLlmModelResolver::class);

        $options->method('resolve')->willReturnMap([
            [CoachRuntimeAssistantResolver::OPTION_ENABLED, true],
            [CoachRuntimeAssistantResolver::OPTION_ID, null],
            ['option.features', [
                'chat' => ['enabled' => true],
                'coach' => [
                    'enabled' => true,
                    'default_allowed_source_types' => ['ai_conversation', 'task'],
                    'auto_prepare_on_create' => false,
                ],
            ]],
        ]);
        $models->method('resolve')->willReturn('coach-model');
        $repo->method('add')->willReturnSelf();
        $repo->method('flush');

        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(function (SaveOptionCommand $command): bool {
                $payload = json_decode($command->value->value ?? '', true);

                return $command->key->value === 'features'
                    && ($payload['chat']['enabled'] ?? null) === true
                    && ($payload['coach']['enabled'] ?? null) === true
                    && ($payload['coach']['default_allowed_source_types'] ?? null) === ['ai_conversation', 'task']
                    && ($payload['coach']['auto_prepare_on_create'] ?? null) === false
                    && isset($payload['coach']['runtime_assistant_id'])
                    && ($payload['coach']['runtime_assistant_enabled'] ?? null) === true;
            }));

        $assistant = (new CoachRuntimeAssistantResolver($repo, $options, $dispatcher, $models))->resolve();

        self::assertInstanceOf(AssistantEntity::class, $assistant);
    }
}
