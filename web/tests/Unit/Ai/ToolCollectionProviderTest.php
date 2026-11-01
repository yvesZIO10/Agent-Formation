<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Infrastructure\Services\Tools\AbstractTool;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\DynamicToolProviderInterface;
use Ai\Infrastructure\Services\Tools\ToolInstructionsProviderInterface;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Ai\Infrastructure\Services\Tools\ToolInterface;
use ArrayIterator;
use Billing\Domain\Entities\PlanSnapshotEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\ValueObjects\PlanConfig;
use IteratorAggregate;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;
use Traversable;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Preferences;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The seam that lets a catalogue which cannot be known at startup reach the
 * model. What matters here is that it costs the twenty-two built-in tools
 * nothing, and that a broken provider costs the reader an answer no more than
 * a broken tool does.
 */
/** Our providers implement both: tools from Portia's contract, instructions from ours. */
interface InstructedToolProvider extends DynamicToolProviderInterface, ToolInstructionsProviderInterface
{
}

final class ToolCollectionProviderTest extends TestCase
{
    public function testAProvidedToolIsOfferedAndCanBeFoundBack(): void
    {
        $collection = $this->collection([$this->provider(['acme__do' => $this->tool()])]);

        $keys = [];
        foreach ($collection->getToolsForMessage($this->message()) as $key => $tool) {
            $keys[] = $key;
        }

        $this->assertSame(['acme__do'], $keys);

        // find() runs inside the streaming loop, which has no message: what
        // was offered has to be findable by name alone.
        $this->assertInstanceOf(ToolInterface::class, $collection->find('acme__do'));
    }

    public function testANameNeverOfferedIsNotFound(): void
    {
        $collection = $this->collection([$this->provider(['acme__do' => $this->tool()])]);

        $this->assertNull($collection->find('acme__do'), 'Nothing was offered yet.');
        $this->assertNull($collection->find('acme__other'));
    }

    /**
     * A provided tool can carry its author's own credential. Leaving it
     * findable after the message it was built for would let the next message
     * reach somebody else's connected account.
     */
    public function testAToolOfferedForOneMessageIsNotFoundForTheNext(): void
    {
        // One collection, as the container hands out: the same instance
        // answers both messages. The provider offers the tool for the first
        // and nothing for the second.
        $provider = $this->createMock(InstructedToolProvider::class);
        $provider->method('getToolsForMessage')->willReturnOnConsecutiveCalls(
            ['acme__do' => $this->tool()],
            [],
        );
        $provider->method('instructionsFor')->willReturn(null);

        $collection = $this->collection([$provider]);

        foreach ($collection->getToolsForMessage($this->message()) as $key => $tool) {
            // consume
        }
        $this->assertInstanceOf(ToolInterface::class, $collection->find('acme__do'));

        foreach ($collection->getToolsForMessage($this->message()) as $key => $tool) {
            // consume
        }

        $this->assertNull(
            $collection->find('acme__do'),
            'The previous message\'s tool must not survive into this one.',
        );
    }

    public function testABrokenProviderIsSkippedRatherThanFatal(): void
    {
        $broken = $this->createMock(InstructedToolProvider::class);
        $broken->method('getToolsForMessage')->willThrowException(new RuntimeException('down'));
        $broken->method('instructionsFor')->willThrowException(new RuntimeException('down'));

        $collection = $this->collection([
            $broken,
            $this->provider(['acme__do' => $this->tool()]),
        ]);

        $keys = [];
        foreach ($collection->getToolsForMessage($this->message()) as $key => $tool) {
            $keys[] = $key;
        }

        $this->assertSame(['acme__do'], $keys);
        $this->assertSame([], $collection->getSystemInstructionsForMessage($this->message()));
    }

    /**
     * Resolving a provider can fail before it is ever asked for tools — a
     * misconfigured option, a dependency that will not construct. That throw
     * happens on the line that advances the loop, so it has to be caught
     * outside it or a single bad option costs the reader their answer.
     */
    public function testAProviderThatCannotBeBuiltIsNotFatal(): void
    {
        $services = $this->createMock(ServiceCollectionInterface::class);
        $services->method('ofType')->willReturn(
            new class implements IteratorAggregate {
                public function getIterator(): Traversable
                {
                    throw new RuntimeException('not resolvable');
                }
            }
        );

        $collection = new ToolCollection(
            $this->createMock(ContainerInterface::class),
            null,
            $services,
        );

        $keys = [];
        foreach ($collection->getToolsForMessage($this->message()) as $key => $tool) {
            $keys[] = $key;
        }

        $this->assertSame([], $keys);
        $this->assertSame([], $collection->getSystemInstructionsForMessage($this->message()));
    }

    public function testWithoutAnyProviderNothingChanges(): void
    {
        $collection = new ToolCollection($this->createMock(ContainerInterface::class));

        $keys = [];
        foreach ($collection->getToolsForMessage($this->message()) as $key => $tool) {
            $keys[] = $key;
        }

        $this->assertSame([], $keys);
    }

    public function testProviderInstructionsReachTheSystemPrompt(): void
    {
        $provider = $this->provider([], 'Connect your Gmail first.');
        $collection = $this->collection([$provider]);

        $this->assertContains(
            'Connect your Gmail first.',
            $collection->getSystemInstructionsForMessage($this->message()),
        );
    }

    /** @param list<DynamicToolProviderInterface> $providers */
    private function collection(array $providers): ToolCollection
    {
        $services = $this->createMock(ServiceCollectionInterface::class);
        $services->method('ofType')->willReturn(
            new class ($providers) implements IteratorAggregate {
                /** @param list<DynamicToolProviderInterface> $providers */
                public function __construct(private array $providers)
                {
                }

                public function getIterator(): Traversable
                {
                    return new ArrayIterator($this->providers);
                }
            }
        );

        return new ToolCollection(
            $this->createMock(ContainerInterface::class),
            null,
            $services,
        );
    }

    /** @param array<string,ToolInterface> $tools */
    private function provider(
        array $tools,
        ?string $instruction = null,
    ): DynamicToolProviderInterface {
        $provider = $this->createMock(InstructedToolProvider::class);
        $provider->method('getToolsForMessage')->willReturn($tools);
        $provider->method('instructionsFor')->willReturn($instruction);

        return $provider;
    }

    private function tool(): ToolInterface
    {
        return new class extends AbstractTool implements ToolInterface {
            public function isEnabled(): bool
            {
                return true;
            }

            public function getDescription(): string
            {
                return 'Does a thing.';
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
                return new CallResponse('done', new CreditCount(0));
            }
        };
    }

    private function message(): MessageEntity
    {
        $plan = $this->createMock(PlanSnapshotEntity::class);
        $plan->method('getConfig')->willReturn(new PlanConfig([]));

        $subscription = $this->createMock(SubscriptionEntity::class);
        $subscription->method('getPlan')->willReturn($plan);

        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('getSubscription')->willReturn($subscription);

        $user = $this->createMock(UserEntity::class);
        $user->method('getPreferences')->willReturn(new Preferences([]));

        $conversation = $this->createMock(ConversationEntity::class);
        $conversation->method('getWorkspace')->willReturn($workspace);
        $conversation->method('getUser')->willReturn($user);
        $conversation->method('isTemporary')->willReturn(false);

        $message = $this->createMock(MessageEntity::class);
        $message->method('getConversation')->willReturn($conversation);
        $message->method('getUser')->willReturn($user);
        $message->method('getOwner')->willReturn($user);

        return $message;
    }
}
