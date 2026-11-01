<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use Ai\Application\Commands\CreateConversationCommand;
use Ai\Application\Commands\GenerateMessageCommand;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Visibility;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use Assistant\Domain\ValueObjects\Name;
use Assistant\Domain\ValueObjects\Status;
use Billing\Domain\ValueObjects\CreditCount;
use Generator;
use Option\Infrastructure\OptionResolver;
use PHPUnit\Framework\TestCase;
use Progression\Application\Services\CoachLlmModelResolver;
use Progression\Application\Services\CoachRuntimeAssistantAdapter;
use Progression\Application\Services\CoachRuntimeAssistantResolver;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;

final class CoachRuntimeAssistantAdapterTest extends TestCase
{
    public function testRunJsonUsesRuntimeAssistantModelAndMarksInternalMessages(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $assistant = (new AssistantEntity(new Name('Coach Runtime')))
            ->setModel(new Model('assistant-native-model'))
            ->setStatus(Status::ACTIVE);
        $assistant->setVisibility(Visibility::PRIVATE);
        $conversation = new ConversationEntity($workspace, $user);
        $runtimeMessage = null;

        $options = $this->createMock(OptionResolver::class);
        $options->method('resolve')->willReturnMap([
            [CoachRuntimeAssistantResolver::OPTION_ENABLED, true],
            [CoachRuntimeAssistantResolver::OPTION_ID, (string) $assistant->getId()],
        ]);

        $assistants = $this->createMock(AssistantRepositoryInterface::class);
        $assistants->expects(self::once())
            ->method('ofId')
            ->willReturn($assistant);

        $modelResolver = $this->createMock(CoachLlmModelResolver::class);
        $modelResolver->expects(self::never())->method('resolve');

        $resolver = new CoachRuntimeAssistantResolver(
            $assistants,
            $options,
            $this->createMock(Dispatcher::class),
            $modelResolver
        );

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::exactly(2))
            ->method('dispatch')
            ->willReturnCallback(function (object $command) use ($conversation, $user, $assistant, &$runtimeMessage): mixed {
                if ($command instanceof CreateConversationCommand) {
                    return $conversation;
                }

                self::assertInstanceOf(GenerateMessageCommand::class, $command);
                self::assertSame('assistant-native-model', $command->model->value);
                self::assertSame($assistant, $command->assistant);
                self::assertNotNull($command->prompt);
                self::assertStringContainsString('Mission interne Coach Avatawork.', $command->prompt->value);

                $parent = Fixtures::userMessage($conversation, $user, 'runtime mission');
                $runtimeMessage = MessageEntity::assistantMessage(
                    $conversation,
                    new Content('{"schema_version":"test.v1","status":"ok"}'),
                    $parent,
                    new CreditCount(0.4),
                    new Model('assistant-native-model'),
                    $assistant
                );

                return $this->stream($runtimeMessage);
            });

        $libraryItems = $this->createMock(LibraryItemRepositoryInterface::class);
        $libraryItems->expects(self::once())->method('flush');

        $result = (new CoachRuntimeAssistantAdapter(
            $resolver,
            $dispatcher,
            $libraryItems,
            $modelResolver
        ))->runJson(
            'planner',
            $workspace,
            $user,
            'Return JSON.',
            ['coach_goal_id' => 'goal-1']
        );

        self::assertTrue($result->isSuccess());
        self::assertSame('ok', $result->payload()['status'] ?? null);
        self::assertTrue($conversation->hasMeta('coach_runtime'));
        self::assertSame('planner', $conversation->getMeta('coach_stage'));
        self::assertInstanceOf(MessageEntity::class, $runtimeMessage);
        self::assertTrue($runtimeMessage->hasMeta('coach_runtime'));
        self::assertSame('planner', $runtimeMessage->getMeta('coach_stage'));
    }

    private function stream(MessageEntity $message): Generator
    {
        yield $message;
    }
}
