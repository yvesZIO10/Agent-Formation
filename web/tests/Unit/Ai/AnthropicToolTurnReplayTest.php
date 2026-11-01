<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\PersonalizationBuilder;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\Anthropic\Client;
use Ai\Infrastructure\Services\Anthropic\MessageHistoryBuilder;
use Ai\Infrastructure\Services\Anthropic\MessageService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Tools\AbstractTool;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Billing\Domain\ValueObjects\CreditCount;
use File\Infrastructure\FileService;
use Gioni06\Gpt3Tokenizer\Gpt3Tokenizer;
use Gioni06\Gpt3Tokenizer\Gpt3TokenizerConfig;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * After a tool call, Anthropic must receive the whole assistant turn back
 * (signed thinking first, then tool_use with a `type`) before the tool
 * result. Sending bare {id,name,input} objects is rejected with HTTP 400.
 */
final class AnthropicToolTurnReplayTest extends TestCase
{
    public function testSecondRoundReplaysSignedThinkingAndTypedToolUse(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, 'What time is it?');

        $tool = new class extends AbstractTool {
            public function isEnabled(): bool
            {
                return true;
            }

            public function getDescription(): string
            {
                return 'Tells the time.';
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
                return new CallResponse('12:00', new CreditCount(0));
            }
        };

        $tools = $this->createMock(ToolCollection::class);
        $tools->method('getToolsForMessage')
            ->willReturn(new \ArrayIterator(['clock' => $tool]));
        $tools->method('find')->with('clock')->willReturn($tool);
        $tools->method('getSystemInstructionsForMessage')->willReturn([]);

        $bodies = [];
        $client = $this->createMock(Client::class);
        $client->expects(self::exactly(2))
            ->method('sendRequest')
            ->willReturnCallback(function (string $method, string $path, array $body) use (&$bodies): Response {
                $bodies[] = $body;

                return count($bodies) === 1
                    ? $this->json([
                        'content' => [
                            ['type' => 'thinking', 'thinking' => 'need the clock', 'signature' => 'sig-1'],
                            ['type' => 'text', 'text' => ''],
                            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'clock', 'input' => ['tz' => 'UTC']],
                        ],
                        'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
                    ])
                    : $this->json([
                        'content' => [['type' => 'text', 'text' => 'It is noon.']],
                        'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
                    ]);
            });
        $client->method('hasCustomKey')->willReturn(false);

        $calculator = $this->createMock(CostCalculator::class);
        $calculator->method('calculate')->willReturn(new CreditCount(0));

        $service = new MessageService(
            $client,
            $calculator,
            new MessageHistoryBuilder(
                $this->createMock(FileService::class),
                new Gpt3Tokenizer(new Gpt3TokenizerConfig()),
            ),
            $tools,
            new PersonalizationBuilder(),
            $this->registry(),
        );

        iterator_to_array($service->generateMessage(new Model('test-anthropic'), $message), false);

        self::assertCount(2, $bodies);
        $messages = $bodies[1]['messages'];
        $assistantTurn = $messages[count($messages) - 2];
        $toolResults = $messages[count($messages) - 1];

        self::assertSame('assistant', $assistantTurn['role']);
        $blocks = json_decode(json_encode($assistantTurn['content']), true);

        // Empty text block dropped; signed thinking precedes the typed tool_use.
        self::assertSame(['thinking', 'tool_use'], array_column($blocks, 'type'));
        self::assertSame('sig-1', $blocks[0]['signature']);
        self::assertSame('need the clock', $blocks[0]['thinking']);
        self::assertSame('toolu_1', $blocks[1]['id']);
        self::assertSame('clock', $blocks[1]['name']);
        self::assertSame(['tz' => 'UTC'], $blocks[1]['input']);

        self::assertSame('user', $toolResults['role']);
        self::assertSame('tool_result', $toolResults['content'][0]['type']);
        self::assertSame('toolu_1', $toolResults['content'][0]['tool_use_id']);
        self::assertSame('12:00', $toolResults['content'][0]['content']);
    }

    private function json(array $payload): Response
    {
        return (new Response())
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(
                json_encode($payload, JSON_THROW_ON_ERROR)
            ));
    }

    private function registry(): ModelRegistry
    {
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetExists')->with('directory')->willReturn(true);
        $registry->method('offsetGet')->with('directory')->willReturn([
            [
                'key' => 'anthropic',
                'models' => [[
                    'key' => 'test-anthropic',
                    'type' => 'llm',
                    'enabled' => true,
                    'capabilities' => ['streaming' => false],
                ]],
            ],
        ]);

        return $registry;
    }
}
