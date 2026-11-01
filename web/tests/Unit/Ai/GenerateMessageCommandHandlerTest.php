<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\GenerateMessageCommandHandler;
use Ai\Application\Commands\GenerateMessageCommand;
use Ai\Application\Services\GenerationRunService;
use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Application\Services\Titler;
use Ai\Domain\Completion\TextCompletionServiceInterface;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\GenerationPhase;
use Ai\Domain\ValueObjects\Token;
use Ai\Domain\ValueObjects\Visibility;
use Ai\Domain\ValueObjects\Stream\FinishPart;
use Ai\Domain\ValueObjects\Stream\ErrorPart;
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\Services\BillingService;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use Tests\Support\Fixtures;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use PHPUnit\Framework\TestCase;

final class GenerateMessageCommandHandlerTest extends TestCase
{
    public function testAdminOutsideWorkspaceIsRejectedBeforeProviderOrBilling(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $admin = new UserEntity(
            new Email('generation-admin-outsider@example.test'),
            new FirstName('Generation'),
            new LastName('Admin'),
        );
        $admin->setRole(Role::ADMIN);
        $conversation = Fixtures::conversation($workspace, $owner);
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::never())->method('assertCanConsume');
        $billing->expects(self::never())->method('consume');
        $command = new GenerateMessageCommand(
            $workspace,
            $admin,
            $conversation,
            'test-chat-model',
        );
        $command->setPrompt('Known cross-tenant UUID');

        $this->expectException(LibraryItemNotFoundException::class);
        iterator_to_array(
            $this->handler($factory, billing: $billing)->handle($command),
            false,
        );
    }

    public function testPrivateConversationIsRejectedBeforeProviderBillingOrMutation(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $colleague = new UserEntity(
            new Email('private-conversation-colleague@example.test'),
            new FirstName('Private'),
            new LastName('Colleague')
        );
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);

        $conversation = Fixtures::conversation($workspace, $owner);
        $conversation->setVisibility(Visibility::PRIVATE);
        $messageCount = iterator_count($conversation->getMessages());

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::never())->method('assertCanConsume');
        $billing->expects(self::never())->method('consume');

        $command = new GenerateMessageCommand(
            $workspace,
            $colleague,
            $conversation,
            'test-chat-model'
        );
        $command->setPrompt('Read a private conversation');

        try {
            iterator_to_array(
                $this->handler($factory, billing: $billing)->handle($command),
                false
            );
            self::fail('A colleague must not mutate a private conversation.');
        } catch (LibraryItemNotFoundException) {
            self::assertSame(
                $messageCount,
                iterator_count($conversation->getMessages())
            );
        }
    }

    public function testTerminalFailedRunIsReplayedWithoutCallingProvider(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');
        $runId = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Do not retry this provider call');
        $cmd->setGenerationRun($runId, $runId, 'failed');

        $parts = iterator_to_array($this->handler($factory)->handle($cmd), false);

        self::assertInstanceOf(ErrorPart::class, $parts[0]);
        // Serialized alongside the message, not under `attributes`, which is
        // where the browser never looked for it.
        self::assertSame('generation_failed', $parts[0]->code);
        self::assertSame($runId, $parts[0]->reference);
        self::assertArrayHasKey('code', $parts[0]->jsonSerialize());
        self::assertInstanceOf(FinishPart::class, $parts[1]);
        self::assertSame('failed', $parts[1]->status);
        self::assertSame($runId, $parts[1]->runId);
    }

    public function testFailedRunReplaysPersistedPartialWithFailedFinish(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $parent = Fixtures::userMessage($conversation, $user, 'Original');
        $partial = \Ai\Domain\Entities\MessageEntity::assistantMessage(
            $conversation,
            new \Ai\Domain\ValueObjects\Content('Partial answer'),
            $parent,
            new CreditCount(1),
            new \Ai\Domain\ValueObjects\Model('test-chat-model')
        );
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');
        $runId = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Do not retry');
        $cmd->setGenerationRun(
            $runId,
            $runId,
            'failed',
            (string) $partial->getId()
        );

        $parts = iterator_to_array($this->handler($factory)->handle($cmd), false);
        $finish = $parts[array_key_last($parts)];

        self::assertSame($partial, $parts[0]);
        self::assertInstanceOf(ErrorPart::class, $parts[1]);
        self::assertInstanceOf(FinishPart::class, $finish);
        self::assertSame('failed', $finish->status);
        self::assertSame((string) $partial->getId(), $finish->messageId);
        self::assertTrue($finish->persisted);
    }

    public function testBillingRejectionKeepsStableStreamCode(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');
        $billing = $this->createMock(BillingService::class);
        $billing->method('assertCanConsume')->willThrowException(
            new InsufficientCreditsException()
        );

        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $connection->executeStatement(<<<'SQL'
CREATE TABLE conversation_generation_run (
 id BLOB PRIMARY KEY, status VARCHAR(16) NOT NULL,
 active_conversation_id BLOB NULL, finished_at DATETIME NULL
)
SQL);
        $runEm = $this->createMock(EntityManagerInterface::class);
        $runEm->method('getConnection')->willReturn($connection);
        $runs = new GenerationRunService($runEm);
        $runId = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Bill this');
        $cmd->setGenerationRun($runId, $runId, 'running');

        $parts = iterator_to_array(
            $this->handler(
                $factory,
                billing: $billing,
                generationRuns: $runs
            )->handle($cmd),
            false
        );

        self::assertInstanceOf(ErrorPart::class, $parts[0]);
        self::assertSame('billing_rejected', $parts[0]->code);
        self::assertFalse($parts[0]->retryable);
        self::assertSame($runId, $parts[0]->reference);
        self::assertSame('failed', $parts[1]->status);
    }

    public function testInternalGenerationWithoutDurableRunStillThrowsFailures(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');
        $billing = $this->createMock(BillingService::class);
        $billing->method('assertCanConsume')->willThrowException(
            new InsufficientCreditsException()
        );
        $runs = new GenerationRunService(
            $this->createMock(EntityManagerInterface::class)
        );
        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Internal coach call');

        $this->expectException(InsufficientCreditsException::class);

        iterator_to_array(
            $this->handler(
                $factory,
                billing: $billing,
                generationRuns: $runs
            )->handle($cmd),
            false
        );
    }

    public function testFailureBeforeProviderStreamStillMarksPersistedAssistant(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::once())
            ->method('create')
            ->willThrowException(new RuntimeException('Provider unavailable'));
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $connection->executeStatement(<<<'SQL'
CREATE TABLE conversation_generation_run (
 id BLOB PRIMARY KEY, status VARCHAR(16) NOT NULL,
 active_conversation_id BLOB NULL, message_id BLOB NULL,
 finished_at DATETIME NULL
)
SQL);
        $runEm = $this->createMock(EntityManagerInterface::class);
        $runEm->method('getConnection')->willReturn($connection);
        $runId = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Persist the failure');
        $cmd->setGenerationRun($runId, $runId, 'running');

        $parts = iterator_to_array(
            $this->handler(
                $factory,
                generationRuns: new GenerationRunService($runEm)
            )->handle($cmd),
            false
        );
        $assistant = $conversation->getLastMessage();

        self::assertNotNull($cmd->partialMessageId);
        self::assertSame((string) $assistant?->getId(), $cmd->partialMessageId);
        self::assertInstanceOf(
            \Ai\Domain\ValueObjects\Parts\ErrorPart::class,
            $assistant?->getParts()->last()
        );
        self::assertSame('failed', $parts[array_key_last($parts)]->status);
        self::assertTrue($parts[array_key_last($parts)]->persisted);
    }

    public function testByokChatStillBillsPlatformServiceCost(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $service = $this->createMock(MessageServiceInterface::class);
        $service->method('generateMessage')
            ->willReturn($this->costedTokenStream('Tool-backed answer', 4));
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($service);
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::once())
            ->method('isBillable')
            ->with($workspace, self::callback(
                static fn(\Ai\Domain\ValueObjects\Model $model): bool =>
                    $model->value === 'test-chat-model'
            ))
            ->willReturn(false);
        $billing->expects(self::once())
            ->method('consume')
            ->with(
                $workspace,
                self::callback(
                    static fn(CreditCount $cost): bool => (float) $cost->value === 4.0
                ),
                self::callback(
                    static fn(\Ai\Domain\ValueObjects\Model $model): bool =>
                        $model->value === 'platform-services'
                )
            );
        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Use a platform tool');

        iterator_to_array(
            $this->handler($factory, billing: $billing)->handle($cmd),
            false
        );

        self::assertSame(4.0, (float) $conversation->getLastMessage()?->getCost()->value);
    }

    public function testNormalChatUsesMessageService(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        $service = $this->createMock(MessageServiceInterface::class);
        $service
            ->expects(self::once())
            ->method('generateMessage')
            ->willReturn($this->tokenStream('Hello back'));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::once())
            ->method('create')
            ->willReturn($service);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Hello');

        $chunks = iterator_to_array($this->handler($factory)->handle($cmd), false);

        $assistant = $conversation->getLastMessage();
        self::assertNotNull($assistant);
        self::assertSame('Hello back', $assistant->getContent()->value);
        self::assertSame(
            ['accepted', 'preparing', 'model', 'finalizing'],
            $this->phaseNames($chunks)
        );
    }

    /** 27/09 : un Agent choisi par la personne reçoit le travail à coup sûr, sans passer par le modèle. */
    public function testAChosenAgentGetsTheWorkWithoutAskingTheModel(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $agent = '01a0e3f5-482d-70cf-ad10-78f21c0b8d5a';
        $tool = $this->createMock(\Ai\Infrastructure\Services\Tools\MessageContextToolInterface::class);
        $tool->method('getDefinitions')->willReturn(['properties' => ['agent_id' => ['enum' => [$agent]]]]);
        $tool->expects(self::once())->method('callForMessage')
            ->with(self::anything(), self::anything(), null, ['agent_id' => $agent, 'task' => 'Une note sur la vidéo IA'])
            ->willReturn(new \Ai\Infrastructure\Services\Tools\CallResponse('{"status":"started","agent":"Rapports","mission_id":"m1"}', new CreditCount(0)));
        $tools = $this->createMock(\Ai\Infrastructure\Services\Tools\ToolCollection::class);
        $tools->method('getToolsForMessage')->willReturnCallback(static function () use ($tool): \Generator { yield 'search_workspace_knowledge' => null; yield 'call_agent' => $tool; });
        $service = $this->createMock(MessageServiceInterface::class);
        $service->expects(self::never())->method('generateMessage');
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($service);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Une note sur la vidéo IA');
        $cmd->agentId = $agent;
        iterator_to_array($this->handler($factory, tools: $tools)->handle($cmd), false);

        $assistant = $conversation->getLastMessage();
        self::assertSame('I’m handing this to Rapports, who is starting on it now.', $assistant->getText());
        self::assertSame(0.0, (float) $assistant->getCost()->value);
    }

    /** t26, 02/10 : le chat a annoncé le Studio vidéo sans rien lancer ; l'annonce est tenue par le serveur. */
    public function testAnAgentTheChatAnnouncesWithoutCallingItIsHandedTheWork(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new class implements \Ai\Infrastructure\Services\Tools\MessageContextToolInterface {
            public array $calls = [];
            public function agents(): array { return [['id' => 'studio', 'name' => 'Studio vidéo'], ['id' => 'rapports', 'name' => 'Rapports']]; }
            public function isEnabled(): bool { return true; }
            public function isAvailableForModel(\Ai\Domain\Entities\MessageEntity $message, \Ai\Domain\ValueObjects\Model $model): bool { return true; }
            public function getDescription(): string { return ''; }
            public function getDefinitions(): array { return ['properties' => ['agent_id' => ['enum' => ['studio', 'rapports']]]]; }
            public function call(\Ai\Domain\Entities\ConversationEntity $conversation, \Workspace\Domain\Entities\WorkspaceEntity $workspace, \User\Domain\Entities\UserEntity $user, ?\Ai\Domain\Embedding\VectorSearchContextInterface $assistant = null, ?array $params = null): \Ai\Infrastructure\Services\Tools\CallResponse
            { return new \Ai\Infrastructure\Services\Tools\CallResponse('{}', new CreditCount(0)); }
            public function callForMessage(\Ai\Domain\Entities\MessageEntity $message, \Ai\Domain\ValueObjects\Model $model, ?\Ai\Domain\Embedding\VectorSearchContextInterface $assistant = null, ?array $params = null): \Ai\Infrastructure\Services\Tools\CallResponse
            { $this->calls[] = $params; return new \Ai\Infrastructure\Services\Tools\CallResponse('{"status":"started","agent":"Studio vidéo","mission_id":"m1"}', new CreditCount(0)); }
            public function getSystemInstructions(?\Ai\Domain\Entities\MessageEntity $message = null): ?string { return null; }
        };
        $tools = $this->createMock(\Ai\Infrastructure\Services\Tools\ToolCollection::class);
        $tools->method('getToolsForMessage')->willReturnCallback(static function () use ($tool): \Generator { yield 'call_agent' => $tool; });
        $service = $this->createMock(MessageServiceInterface::class);
        $service->method('generateMessage')->willReturnCallback(fn () => $this->tokenStream('Je confie la réalisation de ce film court au Studio vidéo, il s’en occupe dès maintenant.'));
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($service);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Demande au Studio vidéo un film court');
        iterator_to_array($this->handler($factory, tools: $tools)->handle($cmd), false);

        self::assertSame([['agent_id' => 'studio', 'task' => 'Demande au Studio vidéo un film court']], $tool->calls);
        // Its own sentence stays: nothing is added when the work started as it said.
        self::assertSame('Je confie la réalisation de ce film court au Studio vidéo, il s’en occupe dès maintenant.', $conversation->getLastMessage()->getText());

        // An answer that only mentions the Agent launches nothing.
        $tool->calls = [];
        $service2 = $this->createMock(MessageServiceInterface::class);
        $service2->method('generateMessage')->willReturnCallback(fn () => $this->tokenStream('Le Studio vidéo s’en occupe toujours.'));
        $factory2 = $this->createMock(AiServiceFactoryInterface::class);
        $factory2->method('create')->willReturn($service2);
        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Où en est le film ?');
        iterator_to_array($this->handler($factory2, tools: $tools)->handle($cmd), false);
        self::assertSame([], $tool->calls);
    }

    public function testChatRejectsModelWhenRegistryOrPlanAccessFails(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::never())
            ->method('create');

        $modelAccess = $this->createMock(WorkspaceModelAccessService::class);
        $modelAccess
            ->expects(self::once())
            ->method('isAccessible')
            ->with($workspace, self::anything(), 'llm')
            ->willReturn(false);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'disabled-chat-model');
        $cmd->setPrompt('Hello');

        $this->expectException(ModelNotAccessibleException::class);

        iterator_to_array($this->handler($factory, $modelAccess)->handle($cmd), false);
    }

    public function testLongProviderStreamIsPersistedWithoutTruncatingResponse(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        $service = $this->createMock(MessageServiceInterface::class);
        $service
            ->expects(self::once())
            ->method('generateMessage')
            ->willReturn($this->longTokenStream('x', 150));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::once())
            ->method('create')
            ->willReturn($service);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Write a long answer');

        iterator_to_array($this->handler($factory)->handle($cmd), false);

        $assistant = $conversation->getLastMessage();
        self::assertNotNull($assistant);
        self::assertSame(str_repeat('x', 150), $assistant->getContent()->value);
    }

    public function testTitleFailureDoesNotHideTheCompletedAssistantResponse(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = new ConversationEntity($workspace, $user);

        $messageService = $this->createMock(MessageServiceInterface::class);
        $messageService
            ->expects(self::once())
            ->method('generateMessage')
            ->willReturn($this->tokenStream('Persisted answer'));

        $titleService = $this->createMock(TextCompletionServiceInterface::class);
        $titleService
            ->expects(self::once())
            ->method('complete')
            ->willThrowException(new RuntimeException('Stale title model'));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::exactly(2))
            ->method('create')
            ->willReturnCallback(static function (string $service) use ($messageService, $titleService) {
                return match ($service) {
                    MessageServiceInterface::class => $messageService,
                    TextCompletionServiceInterface::class => $titleService,
                    default => throw new RuntimeException('Unexpected service ' . $service),
                };
            });

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects(self::once())
            ->method('warning')
            ->with(
                'Conversation title generation failed.',
                self::callback(static fn(array $context): bool =>
                    $context['model'] === 'gpt-4.1-mini'
                    && $context['exception'] instanceof RuntimeException)
            );

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Hello');

        $chunks = iterator_to_array($this->handler($factory, logger: $logger)->handle($cmd), false);
        $assistant = $conversation->getLastMessage();

        self::assertNotNull($assistant);
        self::assertSame('Persisted answer', $assistant->getContent()->value);
        self::assertNull($conversation->getTitle()->value);
        self::assertInstanceOf(FinishPart::class, $chunks[array_key_last($chunks)]);
        self::assertTrue(in_array($assistant, $chunks, true));
    }

    public function testParentMessageResumesConversationWithoutCreatingAnotherUserMessage(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $parent = Fixtures::userMessage($conversation, $user, 'Original prompt');
        $before = iterator_to_array($conversation->getMessages(), false);

        $service = $this->createMock(MessageServiceInterface::class);
        $service
            ->expects(self::once())
            ->method('generateMessage')
            ->willReturn($this->tokenStream('Regenerated answer'));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::once())
            ->method('create')
            ->willReturn($service);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setParent((string) $parent->getId());

        iterator_to_array($this->handler($factory)->handle($cmd), false);

        $after = iterator_to_array($conversation->getMessages(), false);
        $assistant = $conversation->getLastMessage();

        self::assertCount(count($before) + 1, $after);
        self::assertSame('Regenerated answer', $assistant?->getContent()->value);
        self::assertSame($parent, $assistant?->getParent());
    }

    public function testAssistantParentRegeneratesFromItsUserParent(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $userMessage = Fixtures::userMessage($conversation, $user, 'Original prompt');
        $oldAssistant = \Ai\Domain\Entities\MessageEntity::assistantMessage(
            $conversation,
            new \Ai\Domain\ValueObjects\Content('Old answer'),
            $userMessage,
            new CreditCount(0),
            new \Ai\Domain\ValueObjects\Model('test-chat-model')
        );

        $service = $this->createMock(MessageServiceInterface::class);
        $service->expects(self::once())
            ->method('generateMessage')
            ->with(self::anything(), $userMessage, self::anything())
            ->willReturn($this->tokenStream('New answer'));
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($service);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setParent((string) $oldAssistant->getId());

        iterator_to_array($this->handler($factory)->handle($cmd), false);

        self::assertSame($userMessage, $conversation->getLastMessage()?->getParent());
        self::assertSame('New answer', $conversation->getLastMessage()?->getText());
    }

    public function testGeneratedFileChunkIsAttachedToAssistantMessage(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $generatedFile = $this->file('generated/report.pdf');

        $service = $this->createMock(MessageServiceInterface::class);
        $service
            ->expects(self::once())
            ->method('generateMessage')
            ->willReturn($this->fileThenTokenStream($generatedFile, 'Voici le PDF.'));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::once())
            ->method('create')
            ->willReturn($service);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Genere un PDF');

        iterator_to_array($this->handler($factory)->handle($cmd), false);

        $assistant = $conversation->getLastMessage();
        self::assertNotNull($assistant);
        self::assertSame('Voici le PDF.', $assistant->getContent()->value);
        self::assertEquals(3.5, $assistant->getCost()->value);

        $files = iterator_to_array($assistant->getFiles(), false);
        self::assertSame([$generatedFile], $files);
    }

    public function testWorkFolderContextStoresValidFolderOnConversation(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Project context',
            $user
        );

        $workFolders = $this->createMock(WorkFolderRepositoryInterface::class);
        $workFolders
            ->expects(self::once())
            ->method('ofId')
            ->willReturn($folder);

        $service = $this->createMock(MessageServiceInterface::class);
        $service
            ->expects(self::once())
            ->method('generateMessage')
            ->willReturn($this->tokenStream('Using folder context'));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::once())
            ->method('create')
            ->willReturn($service);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Use project context');
        $cmd->setWorkFolder((string) $folder->getId());

        iterator_to_array($this->handler($factory, workFolders: $workFolders)->handle($cmd), false);

        self::assertSame((string) $folder->getId(), $conversation->getMeta('work_folder_id'));
    }

    public function testWorkFolderContextEmitsContextPhaseBeforeModelCall(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $folder = new WorkFolderEntity(
            $workspace,
            WorkFolderType::PROJECT,
            'Project context',
            $user
        );

        $workFolders = $this->createMock(WorkFolderRepositoryInterface::class);
        $workFolders
            ->expects(self::once())
            ->method('ofId')
            ->willReturn($folder);

        $service = $this->createMock(MessageServiceInterface::class);
        $service
            ->expects(self::once())
            ->method('generateMessage')
            ->willReturn($this->tokenStream('Using folder context'));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::once())
            ->method('create')
            ->willReturn($service);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Use project context');
        $cmd->setWorkFolder((string) $folder->getId());

        $chunks = iterator_to_array($this->handler($factory, workFolders: $workFolders)->handle($cmd), false);

        self::assertSame(
            ['accepted', 'preparing', 'context', 'model', 'finalizing'],
            $this->phaseNames($chunks)
        );
    }

    public function testWorkFolderContextIgnoresFolderFromAnotherWorkspace(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [$otherUser, $otherWorkspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $foreignFolder = new WorkFolderEntity(
            $otherWorkspace,
            WorkFolderType::PROJECT,
            'Foreign project',
            $otherUser
        );

        $workFolders = $this->createMock(WorkFolderRepositoryInterface::class);
        $workFolders
            ->expects(self::once())
            ->method('ofId')
            ->willReturn($foreignFolder);

        $service = $this->createMock(MessageServiceInterface::class);
        $service
            ->expects(self::once())
            ->method('generateMessage')
            ->willReturn($this->tokenStream('Hello back'));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::once())
            ->method('create')
            ->willReturn($service);

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Use project context');
        $cmd->setWorkFolder((string) $foreignFolder->getId());

        iterator_to_array($this->handler($factory, workFolders: $workFolders)->handle($cmd), false);

        self::assertFalse($conversation->hasMeta('work_folder_id'));
    }

    public function testCorruptImageUploadIsRejectedBeforeModelCall(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::never())
            ->method('create');

        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('generatePath')->willReturn('uploads/chat/broken.png');
        $cdn->expects(self::never())->method('write');

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Analyse this image');
        $cmd->files = [$this->uploadedFile('broken.png', 'not-an-image', 12)];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The image file is invalid or corrupted.');

        iterator_to_array($this->handler($factory, cdn: $cdn)->handle($cmd), false);
    }

    public function testOversizedUploadIsRejectedBeforeCdnWrite(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::never())
            ->method('create');

        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method('write');

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Analyse this file');
        $cmd->files = [$this->uploadedFile('large.pdf', 'small-test-body', 25 * 1024 * 1024 + 1)];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The file exceeds the 25 MB limit for the chat.');

        iterator_to_array($this->handler($factory, cdn: $cdn)->handle($cmd), false);
    }


    /** @dataProvider knowledgeStreamCases */
    public function testKnowledgeOutputIsValidatedBeforeStreamingOrPersistence(bool $legacy, bool $interrupted, bool $cited): void
    {
        $previous = $_ENV['INTERNAL_KNOWLEDGE_MODELS'] ?? null;
        $_ENV['INTERNAL_KNOWLEDGE_MODELS'] = 'test-chat-model';
        try {
            [$user, $workspace] = Fixtures::userAndWorkspace();
            $conversation = new ConversationEntity($workspace, $user);
            $providerFinished = false;
            $pendingFlushes = 0;
            $em = $this->createMock(EntityManagerInterface::class);
            $em->method('flush')->willReturnCallback(function () use ($conversation, &$providerFinished, &$pendingFlushes): void {
                if (!$providerFinished && $conversation->getLastMessage()?->getRole() === \Ai\Domain\ValueObjects\MessageRole::ASSISTANT) {
                    $pendingFlushes++;
                    $pending = $conversation->getLastMessage();
                    self::assertStringNotContainsString('SYNTHETIC-CONTENT', $pending->getText() ?? '');
                    self::assertStringNotContainsString('PRIVATE-REASONING', json_encode($pending->getParts(), JSON_THROW_ON_ERROR));
                }
            });
            $stream = (function () use ($legacy, $interrupted, $cited, $conversation, &$providerFinished): \Generator {
                $name = \Ai\Application\Services\WorkspaceKnowledgeCitationGuard::TOOL;
                $result = json_encode(['status' => 'sources_found', 'passages' => [['content' => 'SYNTHETIC-CONTENT']],
                    'citations' => [['id' => 'D1', 'source_id' => 'audit-source', 'title' => 'Synthetic fixture',
                        'url' => 'https://example.test/fixture.txt', 'pages' => []]]], JSON_THROW_ON_ERROR);
                // Before the call nothing comes from a document: this may stream.
                yield $legacy ? new Chunk(new Token('Let me check the documents. '))
                    : new \Ai\Domain\ValueObjects\Stream\TextDeltaPart('Let me check the documents. ');
                if ($legacy) {
                    yield new Chunk(new \Ai\Domain\ValueObjects\Call($name, []));
                    yield new Chunk(new \Ai\Domain\ValueObjects\CallResult($name, [], $result));
                    yield new Chunk(new \Ai\Domain\ValueObjects\ReasoningToken('PRIVATE-REASONING'));
                } else {
                    yield new \Ai\Domain\ValueObjects\Stream\ToolCallPart('audit-call', $name, []);
                    yield new \Ai\Domain\ValueObjects\Stream\ToolResultPart('audit-call', $name, [], $result);
                    yield new \Ai\Domain\ValueObjects\Stream\ReasoningDeltaPart('PRIVATE-REASONING');
                }
                for ($i = 0; $i < 105; $i++) {
                    yield $legacy ? new Chunk(new Token('SYNTHETIC-CONTENT '))
                        : new \Ai\Domain\ValueObjects\Stream\TextDeltaPart('SYNTHETIC-CONTENT ');
                    self::assertStringNotContainsString('SYNTHETIC-CONTENT', $conversation->getLastMessage()->getText() ?? '');
                    self::assertStringNotContainsString('PRIVATE-REASONING', json_encode($conversation->getLastMessage()->getParts(), JSON_THROW_ON_ERROR));
                }
                if ($cited) {
                    yield $legacy ? new Chunk(new Token('[D1]'))
                        : new \Ai\Domain\ValueObjects\Stream\TextDeltaPart('[D1]');
                }
                if ($interrupted) {
                    throw new RuntimeException('Synthetic interrupted provider');
                }
                $providerFinished = true;
                return new CreditCount(0);
            })();
            $service = $this->createMock(MessageServiceInterface::class);
            $service->method('generateMessage')->willReturn($stream);
            $factory = $this->createMock(AiServiceFactoryInterface::class);
            // The default titler is not approved and must never receive the conversation.
            $factory->expects(self::once())->method('create')
                ->with(MessageServiceInterface::class, self::anything())->willReturn($service);
            $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
            $cmd->setPrompt('Read the synthetic fixture');
            $events = [];
            try {
                foreach ($this->handler($factory, entityManager: $em, tools: $this->availableKnowledgeTool())->handle($cmd) as $event) {
                    if ($event instanceof \Ai\Domain\ValueObjects\Stream\TextDeltaPart) {
                        if (str_contains($event->delta, 'SYNTHETIC-CONTENT')) {
                            self::assertTrue($providerFinished, 'A knowledge text delta escaped before validation.');
                        }
                        $events[] = $event->delta;
                    } elseif ($event instanceof Chunk && $event->data instanceof Token && str_contains($event->data->value, 'SYNTHETIC-CONTENT')) {
                        self::fail('A legacy knowledge token escaped before validation.');
                    }
                    self::assertFalse($event instanceof \Ai\Domain\ValueObjects\Stream\ReasoningDeltaPart);
                    self::assertFalse($event instanceof Chunk && $event->data instanceof \Ai\Domain\ValueObjects\ReasoningToken);
                }
                self::assertFalse($interrupted, 'The interrupted stream must fail.');
            } catch (RuntimeException $error) {
                self::assertTrue($interrupted);
                self::assertSame('Synthetic interrupted provider', $error->getMessage());
            }
            self::assertGreaterThan($legacy ? 0 : 1, $pendingFlushes);
            $answer = $conversation->getLastMessage();
            self::assertStringNotContainsString('PRIVATE-REASONING', json_encode($answer->getParts(), JSON_THROW_ON_ERROR));
            if ($interrupted || !$cited) {
                self::assertStringNotContainsString('SYNTHETIC-CONTENT', $answer->getText() ?? '');
                self::assertStringContainsString(\Ai\Application\Services\WorkspaceKnowledgeCitationGuard::SAFE_ABSTENTION, $answer->getText());
            } else {
                self::assertStringContainsString('SYNTHETIC-CONTENT', $answer->getText());
                self::assertStringContainsString('[D1]', implode('', $events));
            }
            if (!$interrupted) {
                self::assertSame('Workspace knowledge', $conversation->getTitle()->value);
            }
        } finally {
            if ($previous === null) { unset($_ENV['INTERNAL_KNOWLEDGE_MODELS']); }
            else { $_ENV['INTERNAL_KNOWLEDGE_MODELS'] = $previous; }
        }
    }

    public static function knowledgeStreamCases(): array
    {
        return [
            'typed invalid answer' => [false, false, false],
            'typed interrupted answer' => [false, true, true],
            'typed valid answer' => [false, false, true],
            'legacy invalid answer' => [true, false, false],
            'legacy interrupted answer' => [true, true, true],
            'legacy valid answer' => [true, false, true],
        ];
    }

    public function testKnowledgeHistoryCannotBeSentToAnUnapprovedModel(): void
    {
        $previous = $_ENV['INTERNAL_KNOWLEDGE_MODELS'] ?? null;
        $_ENV['INTERNAL_KNOWLEDGE_MODELS'] = 'approved-knowledge-model';
        try {
            [$user, $workspace] = Fixtures::userAndWorkspace();
            $conversation = Fixtures::conversation($workspace, $user);
            $parent = Fixtures::userMessage($conversation, $user, 'Original question');
            \Ai\Domain\Entities\MessageEntity::assistantMessage($conversation,
                new \Ai\Domain\ValueObjects\Parts\PartCollection([
                    new \Ai\Domain\ValueObjects\Parts\ToolPart('historic-call',
                        \Ai\Application\Services\WorkspaceKnowledgeCitationGuard::TOOL, [], 'result',
                        '{"status":"abstain","citations":[]}'),
                    new \Ai\Domain\ValueObjects\Parts\TextPart('Previously authorized internal answer'),
                ]), $parent, new CreditCount(0), new \Ai\Domain\ValueObjects\Model('approved-knowledge-model'));
            $messageCount = iterator_count($conversation->getMessages());
            $factory = $this->createMock(AiServiceFactoryInterface::class);
            $factory->expects(self::never())->method('create');
            $billing = $this->createMock(BillingService::class);
            $billing->expects(self::never())->method('assertCanConsume');
            $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'unapproved-model');
            $cmd->setPrompt('Summarize the previous answer');
            try {
                iterator_to_array($this->handler($factory, billing: $billing)->handle($cmd), false);
                self::fail('Internal history must not reach an unapproved provider.');
            } catch (\Ai\Domain\Exceptions\KnowledgeModelNotApprovedException $error) {
                self::assertSame($messageCount, iterator_count($conversation->getMessages()));
                $failure = (new \Ai\Application\Services\GenerationFailureClassifier())->classify($error);
                self::assertSame('knowledge_model_not_approved', $failure->code);
                self::assertFalse($failure->retryable);
            }
        } finally {
            if ($previous === null) { unset($_ENV['INTERNAL_KNOWLEDGE_MODELS']); }
            else { $_ENV['INTERNAL_KNOWLEDGE_MODELS'] = $previous; }
        }
    }


    public function testAnAvailableUnusedKnowledgeToolStillReturnsTheOrdinaryAnswer(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $finished = false;
        $service = $this->createMock(MessageServiceInterface::class);
        $service->method('generateMessage')->willReturn((function () use (&$finished): \Generator {
            yield new \Ai\Domain\ValueObjects\Stream\TextDeltaPart('A normal answer');
            $finished = true;
            return new CreditCount(0);
        })());
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::once())->method('create')->willReturn($service);
        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Hello');
        $text = '';
        foreach ($this->handler($factory, tools: $this->availableKnowledgeTool())->handle($cmd) as $event) {
            if ($event instanceof \Ai\Domain\ValueObjects\Stream\TextDeltaPart) {
                // The tool is there but unused: the answer streams as it comes.
                self::assertFalse($finished);
                $text .= $event->delta;
            }
        }
        self::assertSame('A normal answer', $text);
        self::assertSame('A normal answer', $conversation->getLastMessage()->getText());
    }

    public function testWebCitationsDoNotClassifyAConversationAsInternalKnowledge(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $parent = Fixtures::userMessage($conversation, $user, 'Search the public web');
        \Ai\Domain\Entities\MessageEntity::assistantMessage($conversation,
            new \Ai\Domain\ValueObjects\Parts\PartCollection([
                new \Ai\Domain\ValueObjects\Parts\ToolPart('web-call', 'web_search', [], 'result', '{}'),
                new \Ai\Domain\ValueObjects\Parts\SourcePart('https://example.test/public', 'Public page', citationId: 'S1'),
                new \Ai\Domain\ValueObjects\Parts\TextPart('A public answer [S1]'),
            ]), $parent, new CreditCount(0), new \Ai\Domain\ValueObjects\Model('old-model'));
        $service = $this->createMock(MessageServiceInterface::class);
        $service->method('generateMessage')->willReturn($this->tokenStream('Public follow-up'));
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::once())->method('create')->willReturn($service);
        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'different-model');
        $cmd->setPrompt('Summarize the public answer');
        iterator_to_array($this->handler($factory)->handle($cmd), false);
        self::assertSame('Public follow-up', $conversation->getLastMessage()->getText());
    }


    public function testRegenerationStreamsUntilTheDocumentsAreActuallyConsulted(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $original = \Ai\Domain\Entities\MessageEntity::userMessage($conversation,
            new \Ai\Domain\ValueObjects\Content('Original question'), $user,
            new \Ai\Domain\ValueObjects\Model('historical-model'), new CreditCount(0));
        $tools = $this->availableKnowledgeTool();
        $finished = false;
        $service = $this->createMock(MessageServiceInterface::class);
        $service->method('generateMessage')->willReturn((function () use (&$finished): \Generator {
            yield new \Ai\Domain\ValueObjects\Stream\TextDeltaPart('Regenerated answer');
            $finished = true;
            return new CreditCount(0);
        })());
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::once())->method('create')->willReturn($service);
        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'requested-model');
        $cmd->parent = $original;
        foreach ($this->handler($factory, tools: $tools)->handle($cmd) as $event) {
            if ($event instanceof \Ai\Domain\ValueObjects\Stream\TextDeltaPart) {
                self::assertFalse($finished, 'Nothing came from a document: the answer must stream.');
            }
        }
        self::assertSame('Regenerated answer', $conversation->getLastMessage()->getText());
        self::assertSame('historical-model', $original->getModel()->value);
    }

    private function availableKnowledgeTool(): \Ai\Infrastructure\Services\Tools\ToolCollection
    {
        $tool = $this->createMock(\Ai\Infrastructure\Services\Tools\ToolInterface::class);
        $tool->method('isEnabled')->willReturn(true);
        $tools = $this->createMock(\Ai\Infrastructure\Services\Tools\ToolCollection::class);
        $tools->method('find')->with(\Ai\Application\Services\WorkspaceKnowledgeCitationGuard::TOOL)->willReturn($tool);
        return $tools;
    }

    private function handler(
        AiServiceFactoryInterface $factory,
        ?WorkspaceModelAccessService $modelAccess = null,
        ?WorkFolderRepositoryInterface $workFolders = null,
        ?CdnInterface $cdn = null,
        ?DocumentReader $reader = null,
        ?LoggerInterface $logger = null,
        ?BillingService $billing = null,
        ?GenerationRunService $generationRuns = null,
        ?EntityManagerInterface $entityManager = null,
        ?\Ai\Infrastructure\Services\Tools\ToolCollection $tools = null,
    ): GenerateMessageCommandHandler {
        $em = $entityManager ?? $this->createMock(EntityManagerInterface::class);
        if ($entityManager === null) { $em->method('flush'); }

        return new GenerateMessageCommandHandler(
            new Titler($factory, 'gpt-4.1-mini'),
            $em,
            $this->createMock(UserRepositoryInterface::class),
            $this->createMock(WorkspaceRepositoryInterface::class),
            $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createMock(AssistantRepositoryInterface::class),
            $workFolders ?: $this->createMock(WorkFolderRepositoryInterface::class),
            $factory,
            $this->createMock(EventDispatcherInterface::class),
            $cdn ?: $this->createMock(CdnInterface::class),
            $reader ?: $this->createMock(DocumentReader::class),
            $this->createMock(VectorStoreInterface::class),
            $modelAccess ?: $this->accessibleModels(),
            billing: $billing,
            logger: $logger,
            generationRuns: $generationRuns,
            tools: $tools
        );
    }

    private function accessibleModels(): WorkspaceModelAccessService
    {
        $modelAccess = $this->createMock(WorkspaceModelAccessService::class);
        $modelAccess
            ->method('isAccessible')
            ->willReturn(true);

        return $modelAccess;
    }

    /**
     * @param array<int,mixed> $chunks
     * @return string[]
     */
    private function phaseNames(array $chunks): array
    {
        return array_values(array_map(
            static fn(Chunk $chunk): string => $chunk->data->phase,
            array_filter(
                $chunks,
                static fn(mixed $chunk): bool => $chunk instanceof Chunk
                    && $chunk->data instanceof GenerationPhase
            )
        ));
    }

    /**
     * @return \Generator<int,Chunk,null,CreditCount>
     */
    private function tokenStream(string $text): \Generator
    {
        yield new Chunk(new Token($text));

        return new CreditCount(0);
    }

    /**
     * @return \Generator<int,Chunk,null,CreditCount>
     */
    private function longTokenStream(string $token, int $count): \Generator
    {
        for ($i = 0; $i < $count; $i++) {
            yield new Chunk(new Token($token));
        }

        return new CreditCount(0);
    }

    /**
     * @return \Generator<int,Chunk,null,CreditCount>
     */
    private function costedTokenStream(string $text, float $cost): \Generator
    {
        yield new Chunk(new Token($text));

        return new CreditCount($cost);
    }

    /**
     * @return \Generator<int,Chunk,null,CreditCount>
     */
    private function fileThenTokenStream(FileEntity $file, string $text): \Generator
    {
        yield new Chunk($file);
        yield new Chunk(new Token($text));

        return new CreditCount(3.5);
    }

    private function file(string $name): FileEntity
    {
        return new FileEntity(
            new Storage('local'),
            new ObjectKey($name),
            new Url('https://example.test/' . $name),
            new Size(256)
        );
    }

    private function uploadedFile(string $filename, string $contents, int $size): UploadedFileInterface
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('rewind');
        $stream->method('getContents')->willReturn($contents);

        $file = $this->createMock(UploadedFileInterface::class);
        $file->method('getClientFilename')->willReturn($filename);
        $file->method('getStream')->willReturn($stream);
        $file->method('getSize')->willReturn($size);

        return $file;
    }
}
