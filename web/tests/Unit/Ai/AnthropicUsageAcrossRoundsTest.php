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
 * Anthropic reports usage per request. A tool round is a second request,
 * and its usage used to overwrite the first round's instead of adding to
 * it, so a multi-round answer was billed for its last request only.
 */
final class AnthropicUsageAcrossRoundsTest extends TestCase
{
    public function testTokensOfEveryRoundAreBilledNotJustTheLastOne(): void
    {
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
        $tools->method('getToolsForMessage')->willReturn(new \ArrayIterator(['clock' => $tool]));
        $tools->method('find')->with('clock')->willReturn($tool);
        $tools->method('getSystemInstructionsForMessage')->willReturn([]);

        $round = 0;
        $client = $this->createMock(Client::class);
        $client->method('sendRequest')->willReturnCallback(function () use (&$round): Response {
            $round++;

            return $round === 1
                ? $this->json([
                    'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'clock', 'input' => []]],
                    'usage' => ['input_tokens' => 100, 'output_tokens' => 10],
                ])
                : $this->json([
                    'content' => [['type' => 'text', 'text' => 'It is noon.']],
                    'usage' => ['input_tokens' => 120, 'output_tokens' => 5],
                ]);
        });
        $client->method('hasCustomKey')->willReturn(false);

        // Rate 1 per token on both sides: the cost is the token count.
        $calculator = $this->createMock(CostCalculator::class);
        $calculator->method('calculate')
            ->willReturnCallback(fn(float|int $amount): CreditCount => new CreditCount($amount));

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

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $generator = $service->generateMessage(
            new Model('test-anthropic'),
            Fixtures::userMessage($conversation, $user, 'What time is it?')
        );
        iterator_to_array($generator, false);

        // (100 + 120) input + (10 + 5) output. Before: 120 + 5 = 125.
        self::assertEqualsWithDelta(235.0, $generator->getReturn()->value, 0.0);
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
        $registry->method('offsetGet')->with('directory')->willReturn([[
            'key' => 'anthropic',
            'models' => [[
                'key' => 'test-anthropic',
                'type' => 'llm',
                'enabled' => true,
                'capabilities' => ['streaming' => false],
            ]],
        ]]);

        return $registry;
    }
}
