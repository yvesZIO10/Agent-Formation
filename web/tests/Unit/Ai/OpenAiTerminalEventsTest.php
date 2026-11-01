<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\PersonalizationBuilder;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\ErrorPart;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Stream\UsagePart;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\OpenAi\Client;
use Ai\Infrastructure\Services\OpenAi\InstructionsBuilder;
use Ai\Infrastructure\Services\OpenAi\MessageHistoryBuilder;
use Ai\Infrastructure\Services\OpenAi\MessageService;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Billing\Domain\ValueObjects\CreditCount;
use File\Infrastructure\FileService;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\Fixtures;

/**
 * The Responses API ends a stream with one of three terminal events. Only
 * `response.completed` was handled: a `response.failed` looked like a clean
 * end (truncated text saved as a complete answer, nothing billed) and a
 * `response.incomplete` lost both its usage and the fact that it was cut.
 */
final class OpenAiTerminalEventsTest extends TestCase
{
    public function testAnIncompleteResponseIsBilledAndFlaggedNotSilentlyCompleted(): void
    {
        $parts = iterator_to_array($this->service($this->sse([
            ['type' => 'response.output_text.delta', 'delta' => 'Once upon a'],
            ['type' => 'response.incomplete', 'response' => [
                'incomplete_details' => ['reason' => 'max_output_tokens'],
                'usage' => ['input_tokens' => 7, 'output_tokens' => 3],
            ]],
        ]))->generateMessage(new Model('test-openai'), $this->message()), false);

        $text = array_values(array_filter($parts, fn($p) => $p instanceof TextDeltaPart));
        $usage = array_values(array_filter($parts, fn($p) => $p instanceof UsagePart));
        $errors = array_values(array_filter($parts, fn($p) => $p instanceof ErrorPart));

        self::assertSame('Once upon a', $text[0]->delta);
        self::assertCount(1, $usage, 'usage of a cut answer is real and must be billed');
        self::assertEqualsWithDelta(10.0, $usage[0]->cost->value, 0.0, '7 input + 3 output at rate 1');
        self::assertCount(1, $errors);
        self::assertSame('generation_incomplete', $errors[0]->code);
        self::assertStringContainsString('max_output_tokens', $errors[0]->message);
    }

    public function testAFailedResponseRaisesInsteadOfLookingLikeACleanEnd(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('content filter tripped');

        iterator_to_array($this->service($this->sse([
            ['type' => 'response.output_text.delta', 'delta' => 'Some'],
            ['type' => 'response.failed', 'response' => [
                'error' => ['code' => 'server_error', 'message' => 'content filter tripped'],
            ]],
        ]))->generateMessage(new Model('test-openai'), $this->message()), false);
    }

    private function service(Response $response): MessageService
    {
        $tools = $this->createMock(ToolCollection::class);
        $tools->method('getToolsForMessage')->willReturn(new \ArrayIterator([]));
        $tools->method('getSystemInstructionsForMessage')->willReturn([]);

        $client = $this->createMock(Client::class);
        $client->method('sendRequest')->willReturn($response);
        $client->method('hasCustomKey')->willReturn(false);

        $calculator = $this->createMock(CostCalculator::class);
        $calculator->method('calculate')
            ->willReturnCallback(fn(float|int $amount): CreditCount => new CreditCount($amount));

        return new MessageService(
            $client,
            $calculator,
            new MessageHistoryBuilder($this->createMock(FileService::class)),
            new InstructionsBuilder($tools, new PersonalizationBuilder()),
            $tools,
            $this->registry(),
        );
    }

    private function message()
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        return Fixtures::userMessage($conversation, $user, 'Tell me a story');
    }

    /** @param list<array<string,mixed>> $events */
    private function sse(array $events): Response
    {
        $body = '';
        foreach ($events as $event) {
            $body .= 'data: ' . json_encode($event, JSON_THROW_ON_ERROR) . "\n\n";
        }
        $body .= "data: [DONE]\n\n";

        return (new Response())
            ->withHeader('Content-Type', 'text/event-stream')
            ->withBody((new StreamFactory())->createStream($body));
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
                'capabilities' => ['streaming' => true],
            ]],
        ]]);

        return $registry;
    }
}
