<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\PersonalizationBuilder;
use Ai\Application\Services\StreamPartAssembler;
use Ai\Application\Services\WorkspaceKnowledgeCitationGuard;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\SourcePart;
use Ai\Domain\ValueObjects\Stream\StreamPartInterface;
use Ai\Domain\ValueObjects\Stream\ToolResultPart;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\OpenAi\Client;
use Ai\Infrastructure\Services\OpenAi\InstructionsBuilder;
use Ai\Infrastructure\Services\OpenAi\MessageHistoryBuilder;
use Ai\Infrastructure\Services\OpenAi\MessageService;
use Ai\Infrastructure\Services\Tools\AbstractTool;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Ai\Infrastructure\Services\Tools\MessageContextToolInterface;
use Billing\Domain\ValueObjects\CreditCount;
use File\Infrastructure\FileService;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WorkspaceKnowledgeToolRoundsTest extends TestCase
{
    public function testTwoKnowledgeCallsUseSameRenumberedEvidenceInModelInputAndVisibleSources(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $message = Fixtures::userMessage(Fixtures::conversation($workspace, $user), $user, 'Compare the two Lagon Aurora reports.');
        $tool = new class extends AbstractTool implements MessageContextToolInterface {
            public int $calls = 0;
            public function isAvailableForModel(MessageEntity $message, Model $model): bool
            {
                return $model->value === 'test-openai';
            }
            public function isEnabled(): bool { return true; }
            public function getDescription(): string { return 'Search authorized workspace knowledge.'; }
            public function getDefinitions(): array { return ['type' => 'object', 'properties' => []]; }
            public function call(
                ConversationEntity $conversation,
                WorkspaceEntity $workspace,
                UserEntity $user,
                ?VectorSearchContextInterface $assistant = null,
                ?array $params = null,
            ): CallResponse {
                throw new \LogicException('Legacy invocation must not be used for a contextual tool.');
            }
            public function callForMessage(
                MessageEntity $message,
                Model $model,
                ?VectorSearchContextInterface $assistant = null,
                ?array $params = null,
            ): CallResponse {
                TestCase::assertSame('test-openai', $model->value);
                TestCase::assertSame('test-chat-model', $message->getModel()->value);
                $this->calls++;
                return new CallResponse(json_encode([
                    'status' => 'sources_found',
                    'citations' => [[
                        'id' => 'S1', 'source_id' => 'opaque-' . $this->calls,
                        'title' => 'Report ' . $this->calls,
                        'url' => 'https://tenant.sharepoint.com/report-' . $this->calls . '.pdf',
                        'pages' => [1],
                    ]],
                    'passages' => [['citation_id' => 'S1', 'content' => 'Confidential evidence ' . $this->calls]],
                ], JSON_THROW_ON_ERROR), new CreditCount(0));
            }
        };
        $tools = $this->createMock(ToolCollection::class);
        $tools->method('getToolsForMessage')->with($message, self::callback(static fn (Model $model) => $model->value === 'test-openai'))->willReturn(new \ArrayIterator([WorkspaceKnowledgeCitationGuard::TOOL => $tool]));
        $tools->method('getSystemInstructionsForMessage')->with($message, self::callback(static fn (Model $model) => $model->value === 'test-openai'))->willReturn(['Use grounded citations.']);
        $tools->method('find')->with(WorkspaceKnowledgeCitationGuard::TOOL)->willReturn($tool);
        $client = $this->createMock(Client::class);
        $requests = 0;
        $modelOutputs = [];
        $client->expects(self::exactly(3))->method('sendRequest')->willReturnCallback(
            function (string $method, string $path, array $body) use (&$requests, &$modelOutputs): Response {
                $requests++;
                $modelOutputs = array_values(array_filter($body['input'], static fn ($item) => is_array($item) && ($item['type'] ?? null) === 'function_call_output'));
                self::assertCount($requests - 1, $modelOutputs);
                foreach ($modelOutputs as $index => $output) {
                    $result = json_decode($output['output'], true, 512, JSON_THROW_ON_ERROR);
                    self::assertSame('D' . ($index + 1), $result['citations'][0]['id']);
                    self::assertSame('D' . ($index + 1), $result['passages'][0]['citation_id']);
                    self::assertSame('Confidential evidence ' . ($index + 1), $result['passages'][0]['content']);
                }
                return $requests < 3 ? $this->response([[
                    'type' => 'function_call', 'name' => WorkspaceKnowledgeCitationGuard::TOOL,
                    'call_id' => 'call-' . $requests, 'arguments' => '{}',
                ]]) : $this->response([[
                    'type' => 'message',
                    'content' => [['type' => 'output_text', 'text' => 'First report [D1]. Second report [D2].']],
                ]]);
            },
        );
        $client->method('hasCustomKey')->willReturn(false);
        $calculator = $this->createMock(CostCalculator::class);
        $calculator->method('calculate')->willReturn(new CreditCount(0));
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetExists')->with('directory')->willReturn(true);
        $registry->method('offsetGet')->with('directory')->willReturn([[
            'key' => 'openai', 'models' => [[
                'key' => 'test-openai', 'type' => 'llm', 'enabled' => true, 'capabilities' => ['streaming' => false],
            ]],
        ]]);
        $service = new MessageService($client, $calculator,
            new MessageHistoryBuilder($this->createMock(FileService::class)),
            new InstructionsBuilder($tools, new PersonalizationBuilder()), $tools, $registry, 2);
        $parts = new PartCollection();
        $assembler = new StreamPartAssembler();
        $streamedOutputs = [];
        foreach ($service->generateMessage(new Model('test-openai'), $message) as $stream) {
            if ($stream instanceof ToolResultPart) { $streamedOutputs[] = $stream->result; }
            if ($stream instanceof StreamPartInterface) { $parts = $assembler->fold($parts, $stream); }
        }
        self::assertSame(array_column($modelOutputs, 'output'), $streamedOutputs);
        self::assertSame(2, $tool->calls);
        $guarded = (new WorkspaceKnowledgeCitationGuard())->finalize($parts);
        self::assertTrue($guarded->valid, $guarded->reason ?? '');
        self::assertSame('First report [D1]. Second report [D2].', $guarded->parts->toPlainText());
        $sources = array_values(array_filter($guarded->parts->all(), static fn ($part) => $part instanceof SourcePart));
        self::assertSame(['D1', 'D2'], array_map(static fn (SourcePart $part) => $part->citationId, $sources));
        self::assertSame(['https://tenant.sharepoint.com/report-1.pdf', 'https://tenant.sharepoint.com/report-2.pdf'], array_map(static fn (SourcePart $part) => $part->url, $sources));
        self::assertStringNotContainsString('Confidential evidence', json_encode($guarded->parts, JSON_THROW_ON_ERROR));
    }

    private function response(array $output): Response
    {
        return (new Response())->withHeader('Content-Type', 'application/json')->withBody(
            (new StreamFactory())->createStream(json_encode([
                'output' => $output, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            ], JSON_THROW_ON_ERROR)),
        );
    }
}
