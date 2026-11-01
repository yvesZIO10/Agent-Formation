<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\PersonalizationBuilder;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\OpenAi\InstructionsBuilder;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\ChatHistory;
use Ai\Infrastructure\Services\Tools\GetMemory;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Ai\Infrastructure\Services\Tools\ToolInterface;
use Billing\Domain\Entities\PlanSnapshotEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\ValueObjects\PlanConfig;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use RuntimeException;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * L'injection automatique est ce qui separe une memoire qu'on consulte d'une
 * memoire qui est simplement la. Ces tests verrouillent son declenchement, sa
 * degradation, et le fait qu'elle atteigne bien TOUS les fournisseurs.
 */
final class MemoryInjectionTest extends TestCase
{
    public function testWhatWeKnowAboutTheUserReachesTheSystemPrompt(): void
    {
        [$message, $collection] = $this->scenario(
            new MemoryFakeTool('{"memories": [{"id": "abc", "content": "Allergique aux arachides."}]}')
        );

        $instructions = implode("\n", $collection->getSystemInstructionsForMessage($message));

        self::assertStringContainsString('Allergique aux arachides.', $instructions);
        self::assertStringContainsString('replaces', $instructions);
    }

    /**
     * Le message de l'utilisateur sert de requete : c'est ce qui rend le rappel
     * pertinent plutot que chronologique.
     */
    public function testTheUserMessageIsUsedAsTheRetrievalQuery(): void
    {
        $tool = new MemoryFakeTool('{"memories": [{"id": "abc", "content": "x"}]}');
        [$message, $collection] = $this->scenario($tool);

        $collection->getSystemInstructionsForMessage($message);

        self::assertSame('Hello', $tool->lastParams['query'] ?? null);
    }

    public function testAnEmptyMemorySetDoesNotBloatThePrompt(): void
    {
        [$message, $collection] = $this->scenario(
            new MemoryFakeTool('{"memories": [], "retrieval": {"total_count": 0}}')
        );

        $instructions = implode("\n", $collection->getSystemInstructionsForMessage($message));

        self::assertStringNotContainsString('What you already know', $instructions);
        self::assertStringContainsString('memory instructions', $instructions);
    }

    /**
     * Une panne du rappel ne doit jamais faire echouer le tour de chat : on
     * retombe sur les instructions de base de l'outil.
     */
    public function testAFailingRetrievalStillYieldsTheBaseInstruction(): void
    {
        [$message, $collection] = $this->scenario(new MemoryFakeTool(null, throws: true));

        $instructions = $collection->getSystemInstructionsForMessage($message);

        self::assertContains('memory instructions', $instructions);
    }

    public function testAnErrorPayloadIsNotInjected(): void
    {
        [$message, $collection] = $this->scenario(
            new MemoryFakeTool('{"error": "something went wrong"}')
        );

        $instructions = implode("\n", $collection->getSystemInstructionsForMessage($message));

        self::assertStringNotContainsString('something went wrong', $instructions);
    }

    /**
     * Regression du trou decouvert pendant la conception : InstructionsBuilder,
     * utilise par OpenAI ET xAI, bouclait sur getSystemInstructions() outil par
     * outil et court-circuitait toute injection dependant du message.
     */
    public function testOpenAiInstructionsBuilderReceivesTheInjectedContext(): void
    {
        [$message, $collection] = $this->scenario(
            new MemoryFakeTool('{"memories": [{"id": "abc", "content": "Allergique aux arachides."}]}')
        );

        $built = (new InstructionsBuilder($collection, new PersonalizationBuilder()))->build($message);

        self::assertNotNull($built);
        self::assertStringContainsString(
            'Allergique aux arachides.',
            $built,
            'OpenAI et xAI doivent recevoir le meme contexte qu\'Anthropic.'
        );
    }

    /**
     * Une conversation temporaire ne doit rien recevoir : get_memory fait partie
     * des outils de contexte, deja exclus dans ce cas.
     */
    public function testATemporaryConversationReceivesNoMemoryContext(): void
    {
        [$message, $collection] = $this->scenario(
            new MemoryFakeTool('{"memories": [{"id": "abc", "content": "Allergique aux arachides."}]}')
        );

        $message->getConversation()->markTemporary(new DateTimeImmutable('+1 day'), \Ai\Domain\ValueObjects\PrivateSessionId::generate());

        $instructions = implode("\n", $collection->getSystemInstructionsForMessage($message));

        self::assertStringNotContainsString('Allergique aux arachides.', $instructions);
    }

    /**
     * @return array{0: MessageEntity, 1: ToolCollection}
     */
    private function scenario(MemoryFakeTool $tool): array
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        $plan = $this->createMock(PlanSnapshotEntity::class);
        $plan->method('getConfig')->willReturn(new PlanConfig([
            'chat' => ['is_enabled' => true],
            'tools' => ['memory' => true],
        ]));

        $subscription = $this->createMock(SubscriptionEntity::class);
        $subscription->method('getPlan')->willReturn($plan);

        $property = new ReflectionProperty($workspace, 'subscription');
        $property->setAccessible(true);
        $property->setValue($workspace, $subscription);

        $conversation = Fixtures::conversation($workspace, $user);
        $message = MessageEntity::userMessage(
            $conversation,
            new Content('Hello'),
            $user,
            new Model('test-chat-model'),
            new CreditCount(0)
        );

        $collection = new ToolCollection($this->createMock(ContainerInterface::class));
        $collection->add(GetMemory::LOOKUP_KEY, $tool);
        $collection->add(ChatHistory::LOOKUP_KEY, new MemoryFakeTool('history', label: 'history'));

        return [$message, $collection];
    }
}

final class MemoryFakeTool implements ToolInterface
{
    /** @var array<string,mixed>|null */
    public ?array $lastParams = null;

    public function __construct(
        private ?string $payload,
        private bool $throws = false,
        private string $label = 'memory',
    ) {
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function getDescription(): string
    {
        return $this->label;
    }

    public function getDefinitions(): array
    {
        return ['type' => 'object', 'properties' => []];
    }

    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        $this->lastParams = $params;

        if ($this->throws) {
            throw new RuntimeException('retrieval down');
        }

        return new CallResponse((string) $this->payload, new CreditCount(0));
    }

    public function getSystemInstructions(?\Ai\Domain\Entities\MessageEntity $message = null): ?string
    {
        return $this->label . ' instructions';
    }
}
