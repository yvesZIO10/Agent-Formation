<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\PersonalizationBuilder;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Exceptions\GenerationCancelledException;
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
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\Fixtures;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A tool that throws anything other than CallException used to abort the
 * whole generation: the user lost the answer while the tokens were already
 * billed. The model must instead receive a failure result and finish.
 * A cancellation (client hung up) is not a tool failure and still propagates.
 */
final class ToolFailureToleranceTest extends TestCase
{
    public function testAnUnexpectedToolErrorBecomesAResultAndTheAnswerCompletes(): void
    {
        $tool = $this->tool(new RuntimeException('SQLSTATE[HY000]: connection lost'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with('Chat tool call failed.', self::callback(
                fn(array $ctx): bool => $ctx['tool'] === 'clock' && $ctx['exception'] instanceof RuntimeException
            ));

        $bodies = [];
        $parts = iterator_to_array($this->service($tool, $logger, $bodies)->generateMessage(
            new Model('test-openai'),
            $this->message()
        ), false);

        $results = array_values(array_filter($parts, fn($p) => $p instanceof ToolResultPart));
        self::assertCount(1, $results);
        self::assertStringContainsString('"clock" tool failed', $results[0]->result);
        self::assertStringNotContainsString('SQLSTATE', $results[0]->result, 'internal error text must not reach the model');

        self::assertCount(2, $bodies, 'the model gets a second round with the failure as tool output');
        // The service appends provider items as stdClass and its own as arrays.
        $input = json_decode(json_encode($bodies[1]['input'], JSON_THROW_ON_ERROR), true);
        $outputs = array_values(array_filter($input, fn($i) => ($i['type'] ?? null) === 'function_call_output'));
        self::assertCount(1, $outputs);
        self::assertStringContainsString('"clock" tool failed', $outputs[0]['output']);
    }

    public function testACancellationRaisedInsideAToolStillPropagates(): void
    {
        $tool = $this->tool(new GenerationCancelledException());
        $bodies = [];

        $this->expectException(GenerationCancelledException::class);
        iterator_to_array($this->service($tool, null, $bodies)->generateMessage(
            new Model('test-openai'),
            $this->message()
        ), false);
    }

    private function tool(Throwable $failure): AbstractTool
    {
        return new class ($failure) extends AbstractTool {
            public function __construct(private Throwable $failure)
            {
            }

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
                throw $this->failure;
            }
        };
    }

    /**
     * @param array<int,array<string,mixed>> $bodies captured request bodies
     */
    private function service(AbstractTool $tool, ?LoggerInterface $logger, array &$bodies): MessageService
    {
        $tools = $this->createMock(ToolCollection::class);
        $tools->method('getToolsForMessage')->willReturn(new \ArrayIterator(['clock' => $tool]));
        $tools->method('find')->with('clock')->willReturn($tool);
        $tools->method('getSystemInstructionsForMessage')->willReturn([]);

        $client = $this->createMock(Client::class);
        $client->method('sendRequest')
            ->willReturnCallback(function (string $method, string $path, array $body) use (&$bodies): Response {
                $bodies[] = $body;

                return count($bodies) === 1 ? $this->toolCallResponse() : $this->textResponse();
            });
        $client->method('hasCustomKey')->willReturn(false);

        $calculator = $this->createMock(CostCalculator::class);
        $calculator->method('calculate')->willReturn(new CreditCount(0));

        return new MessageService(
            $client,
            $calculator,
            new MessageHistoryBuilder($this->createMock(FileService::class)),
            new InstructionsBuilder($tools, new PersonalizationBuilder()),
            $tools,
            $this->registry(),
            8,
            $logger,
        );
    }

    private function message()
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        return Fixtures::userMessage($conversation, $user, 'What time is it?');
    }

    private function toolCallResponse(): Response
    {
        return $this->json([
            'output' => [[
                'type' => 'function_call',
                'name' => 'clock',
                'call_id' => 'call_1',
                'arguments' => '{}',
            ]],
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ]);
    }

    private function textResponse(): Response
    {
        return $this->json([
            'output' => [[
                'type' => 'message',
                'content' => [['type' => 'output_text', 'text' => 'The clock is unavailable right now.']],
            ]],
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
        $registry->method('offsetGet')->with('directory')->willReturn([[
            'key' => 'openai',
            'models' => [[
                'key' => 'test-openai',
                'type' => 'llm',
                'enabled' => true,
                'capabilities' => ['streaming' => false],
            ]],
        ]]);

        return $registry;
    }
}
