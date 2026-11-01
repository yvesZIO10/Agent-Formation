<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\PersonalizationBuilder;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\ToolResultPart;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\OpenAi\Client;
use Ai\Infrastructure\Services\OpenAi\InstructionsBuilder;
use Ai\Infrastructure\Services\OpenAi\MessageHistoryBuilder;
use Ai\Infrastructure\Services\OpenAi\MessageService;
use Ai\Infrastructure\Services\Tools\AbstractTool;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Billing\Domain\ValueObjects\CreditCount;
use File\Infrastructure\FileService;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ToolRoundLimitTest extends TestCase
{
    /** @dataProvider roundLimits */
    public function testTheLastAllowedRoundIsAnsweredWithoutToolsInsteadOfFailing(int $configured, ?array $params): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, 'Loop');
        $tool = $this->tool();
        $bodies = [];

        $client = $this->client(function () use (&$bodies): Response {
            return $this->toolCallResponse(1);
        }, $bodies);

        $parts = iterator_to_array(
            $this->service($client, $tool, maxToolRounds: $configured)->generateMessage(new Model('test-openai'), $message, $params),
            false
        );

        // Two rounds executed, then one request without tools; the mock
        // still answers with a call, which ends the loop instead of looping.
        self::assertSame(2, $tool->calls);
        self::assertCount(4, $bodies);
        self::assertArrayHasKey('tools', $bodies[2]);
        self::assertArrayNotHasKey('tools', $bodies[3], 'the final round withdraws the tools');
        self::assertArrayNotHasKey('tool_choice', $bodies[3]);
        self::assertNotEmpty($parts);
    }

    public static function roundLimits(): iterable
    {
        yield 'configured ceiling' => [2, null];
        yield 'lower per-message budget' => [8, ['max_tool_rounds' => 2]];
        yield 'message cannot raise ceiling' => [2, ['max_tool_rounds' => 20]];
    }

    /** agent-08, 02/10: eight connectors read, every tool withdrawn, and the chat could only fall silent. */
    public function testAtTheCapTheChatMayStillHandTheWorkToAnAgentOnce(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, 'Une note selon notre charte');
        $read = $this->tool();
        $handover = $this->tool();
        $bodies = [];
        $client = $this->client(function () use (&$bodies): Response {
            return match (count($bodies)) {
                1, 2, 3 => $this->toolCallResponse(1),
                4 => $this->json(['output' => [['type' => 'function_call', 'name' => 'call_agent', 'call_id' => 'call-agent', 'arguments' => '{}']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]),
                default => $this->textResponse(),
            };
        }, $bodies);
        $tools = $this->createMock(ToolCollection::class);
        $tools->method('getToolsForMessage')->willReturn(new \ArrayIterator(['loop' => $read, 'call_agent' => $handover]));
        $tools->method('find')->willReturnCallback(fn (string $name) => $name === 'call_agent' ? $handover : $read);
        $tools->method('getSystemInstructionsForMessage')->willReturn([]);

        iterator_to_array($this->service($client, $read, maxToolRounds: 2, tools: $tools)->generateMessage(new Model('test-openai'), $message), false);

        self::assertSame(2, $read->calls, 'reading stops at the cap');
        self::assertSame(['call_agent'], array_map(fn ($t) => $t['name'] ?? $t['function']['name'] ?? '', $bodies[3]['tools']), 'the last request keeps the hand-over only');
        self::assertSame(1, $handover->calls, 'the hand-over runs');
        self::assertCount(5, $bodies);
        self::assertArrayNotHasKey('tools', $bodies[4], 'then the chat writes its answer, without tools');
    }

    public function testAtMostFiveCallsOfOneTurnAreExecutedTheRestAreSkipped(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, 'Fan out');
        $tool = $this->tool();
        $bodies = [];

        $client = $this->client(function () use (&$bodies): Response {
            return count($bodies) === 1 ? $this->toolCallResponse(7) : $this->textResponse();
        }, $bodies);

        $parts = iterator_to_array(
            $this->service($client, $tool, maxToolRounds: 8)->generateMessage(new Model('test-openai'), $message),
            false
        );

        $results = array_values(array_filter($parts, fn($p) => $p instanceof ToolResultPart));
        self::assertSame(ToolCollection::MAX_CALLS_PER_TURN, $tool->calls);
        self::assertCount(7, $results, 'every call still gets a result so the transcript stays valid');
        self::assertStringContainsString('Skipped', $results[6]->result);
    }

    private function tool(): AbstractTool
    {
        return new class extends AbstractTool {
            public int $calls = 0;

            public function isEnabled(): bool
            {
                return true;
            }

            public function getDescription(): string
            {
                return 'Always asks the model to continue.';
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
                $this->calls++;
                return new CallResponse('continue', new CreditCount(0));
            }
        };
    }

    /** @param array<int,array<string,mixed>> $bodies */
    private function client(callable $respond, array &$bodies): Client
    {
        $client = $this->createMock(Client::class);
        $client->method('sendRequest')
            ->willReturnCallback(function (string $method, string $path, array $body) use (&$bodies, $respond): Response {
                $bodies[] = $body;

                return $respond();
            });
        $client->method('hasCustomKey')->willReturn(false);

        return $client;
    }

    private function service(Client $client, AbstractTool $tool, int $maxToolRounds, ?ToolCollection $tools = null): MessageService
    {
        if ($tools === null) {
            $tools = $this->createMock(ToolCollection::class);
            $tools->method('getToolsForMessage')->willReturn(new \ArrayIterator(['loop' => $tool]));
            $tools->method('find')->with('loop')->willReturn($tool);
            $tools->method('getSystemInstructionsForMessage')->willReturn([]);
        }

        $calculator = $this->createMock(CostCalculator::class);
        $calculator->method('calculate')->willReturn(new CreditCount(0));

        return new MessageService(
            $client,
            $calculator,
            new MessageHistoryBuilder($this->createMock(FileService::class)),
            new InstructionsBuilder($tools, new PersonalizationBuilder()),
            $tools,
            $this->registry(),
            $maxToolRounds
        );
    }

    private function toolCallResponse(int $calls): Response
    {
        $output = [];
        for ($i = 0; $i < $calls; $i++) {
            $output[] = [
                'type' => 'function_call',
                'name' => 'loop',
                'call_id' => 'call-' . uniqid(),
                'arguments' => '{}',
            ];
        }

        return $this->json(['output' => $output, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
    }

    private function textResponse(): Response
    {
        return $this->json([
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'done']]]],
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ]);
    }

    private function json(array $payload): Response
    {
        return (new Response())
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode($payload, JSON_THROW_ON_ERROR)));
    }

    private function registry(): ModelRegistry
    {
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetExists')->with('directory')->willReturn(true);
        $registry->method('offsetGet')->with('directory')->willReturn([
            [
                'key' => 'openai',
                'models' => [[
                    'key' => 'test-openai',
                    'type' => 'llm',
                    'enabled' => true,
                    'capabilities' => ['streaming' => false],
                ]],
            ],
        ]);

        return $registry;
    }

}
