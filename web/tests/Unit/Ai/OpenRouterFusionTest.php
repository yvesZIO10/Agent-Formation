<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\PersonalizationBuilder;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Stream\ToolCallPart;
use Ai\Domain\ValueObjects\Stream\ToolResultPart;
use Ai\Domain\ValueObjects\Stream\UsagePart;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Custom\Client;
use Ai\Infrastructure\Services\Custom\Helper;
use Ai\Infrastructure\Services\Custom\MessageService;
use Ai\Infrastructure\Services\Custom\StreamResponse;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Ai\Infrastructure\Services\Tools\ToolInterface;
use Billing\Domain\Entities\PlanSnapshotEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\CreditCount;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\BlurHash;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use File\Infrastructure\FileService;
use Gioni06\Gpt3Tokenizer\Gpt3Tokenizer;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Admin\Api\Models\UpdateModelApi;
use Presentation\Validation\Validator;
use Shared\Infrastructure\Helpers\AssetHelper;
use Shared\Infrastructure\Security\ModelRegistrySecretCipher;
use Shared\Infrastructure\Services\ModelRegistry;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use Tests\Support\InMemoryKeyEncryptionKeyProvider;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class OpenRouterFusionTest extends TestCase
{
    public function testFusionPayloadUsesOpenRouterFusionPluginPreset(): void
    {
        $body = (new Helper())->prepareChatCompletionsBody(
            new Model('openrouter/fusion:general-budget'),
            ['messages' => []],
            [
                'config' => [
                    'openrouter_model' => 'openrouter/fusion',
                    'fusion_preset' => 'general-budget',
                ],
            ]
        );

        self::assertSame('openrouter/fusion', $body['model']);
        self::assertSame(
            [
                [
                    'id' => 'fusion',
                    'preset' => 'general-budget',
                ],
            ],
            $body['plugins']
        );
    }

    public function testFusionPayloadUsesCustomPanelWhenConfigured(): void
    {
        $body = (new Helper())->prepareChatCompletionsBody(
            new Model('openrouter/fusion:general-budget'),
            ['messages' => []],
            [
                'config' => [
                    'openrouter_model' => 'openrouter/fusion',
                    'fusion_mode' => 'custom',
                    'fusion_preset' => 'general-budget',
                    'fusion_analysis_models' => [
                        'openai/gpt-5.1',
                        'google/gemini-pro-latest',
                    ],
                    'fusion_judge_model' => 'anthropic/claude-opus-latest',
                    'fusion_max_tool_calls' => 12,
                ],
            ]
        );

        self::assertSame('openrouter/fusion', $body['model']);
        self::assertSame(
            [
                [
                    'id' => 'fusion',
                    'analysis_models' => [
                        'openai/gpt-5.1',
                        'google/gemini-pro-latest',
                    ],
                    'model' => 'anthropic/claude-opus-latest',
                    'max_tool_calls' => 12,
                ],
            ],
            $body['plugins']
        );
    }

    public function testOpenRouterModelSlugKeepsProviderNamespace(): void
    {
        $modelName = (new Helper())->resolveModelName(
            new Model('openrouter/openai/gpt-5.1'),
            ['config' => []]
        );

        self::assertSame('openai/gpt-5.1', $modelName);
    }

    public function testCustomMessageServiceMapsPortiaReasoningControls(): void
    {
        $extended = [
            'mode' => 'extended',
            'effort' => [
                'options' => ['minimal', 'low', 'medium', 'high'],
            ],
        ];

        $this->assertCustomReasoningPayload(
            $extended,
            ['reasoning' => 'high'],
            'high'
        );
        $this->assertCustomReasoningPayload($extended, null, 'none');
        $this->assertCustomReasoningPayload(
            ['mode' => 'optional'],
            ['reasoning' => true],
            'low'
        );
        $this->assertCustomReasoningPayload(true, ['reasoning' => true], null);
    }

    public function testMessageServiceSendsFusionPayloadToOpenRouter(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, 'Compare both options.');
        $model = new Model('openrouter/fusion:general-budget');

        $client = $this
            ->getMockBuilder(Client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['sendRequest'])
            ->getMock();

        $client
            ->expects(self::once())
            ->method('sendRequest')
            ->with(
                self::callback(
                    fn(Model $sentModel): bool => $sentModel->value === 'openrouter/fusion:general-budget'
                ),
                'POST',
                '/chat/completions',
                self::callback(function (array $body): bool {
                    self::assertSame('openrouter/fusion', $body['model']);
                    self::assertSame(
                        [
                            [
                                'id' => 'fusion',
                                'preset' => 'general-budget',
                            ],
                        ],
                        $body['plugins']
                    );
                    self::assertFalse($body['stream']);
                    self::assertArrayNotHasKey('stream_options', $body);

                    return true;
                })
            )
            ->willReturn($this->chatCompletionResponse());

        $tokenizer = $this
            ->getMockBuilder(Gpt3Tokenizer::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['count'])
            ->getMock();
        $tokenizer
            ->method('count')
            ->willReturn(3);

        $calculator = $this->createMock(CostCalculator::class);
        $calculator
            ->method('calculate')
            ->willReturn(new CreditCount(0));

        $tools = $this->createMock(ToolCollection::class);
        $tools
            ->method('getSystemInstructionsForMessage')
            ->willReturn([]);

        $service = new MessageService(
            $client,
            $tokenizer,
            $calculator,
            $this->createMock(FileService::class),
            $tools,
            new PersonalizationBuilder(),
            new Helper(),
            $this->registry([
                [
                    'key' => 'openrouter',
                    'custom' => true,
                    'models' => [
                        [
                            'custom' => true,
                            'type' => 'llm',
                            'key' => 'openrouter/fusion:general-budget',
                            'name' => 'Fusion Budget',
                            'enabled' => true,
                            'capabilities' => [
                                'function_calling' => false,
                            ],
                            'config' => [
                                'openrouter_model' => 'openrouter/fusion',
                                'fusion_preset' => 'general-budget',
                                'premium' => true,
                            ],
                        ],
                    ],
                ],
            ])
        );

        $chunks = iterator_to_array($service->generateMessage($model, $message), false);

        self::assertNotEmpty($chunks);
        self::assertInstanceOf(TextDeltaPart::class, $chunks[0]);
        self::assertSame('Hello from Fusion', $chunks[0]->delta);
    }

    public function testCustomMessageServiceDoesNotFallbackAfterToolResult(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, 'Genere un PDF.');
        $model = new Model('openrouter/google/gemini-flash-latest');
        $requests = [];
        $pdfTool = $this->customTool('PDF generated successfully.');

        $client = $this
            ->getMockBuilder(Client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['sendRequest'])
            ->getMock();

        $client
            ->expects(self::exactly(2))
            ->method('sendRequest')
            ->willReturnCallback(function (
                Model $sentModel,
                string $method,
                string $path,
                array $body
            ) use (&$requests): Response {
                $requests[] = $body;

                return count($requests) === 1
                    ? $this->streamingToolCallResponse('generate_pdf', '{"content":"Hello"}')
                    : $this->answerStreamingResponse();
            });

        $tools = $this->createMock(ToolCollection::class);
        $tools
            ->method('getSystemInstructionsForMessage')
            ->willReturn([]);
        $tools
            ->method('getToolsForMessage')
            ->willReturn(new \ArrayIterator([
                'generate_pdf' => $pdfTool,
            ]));
        $tools
            ->expects(self::once())
            ->method('find')
            ->with('generate_pdf')
            ->willReturn($pdfTool);

        $service = $this->customMessageService($client, $tools, [
            [
                'custom' => true,
                'type' => 'llm',
                'key' => 'openrouter/google/gemini-flash-latest',
                'name' => 'Gemini Flash Latest',
                'enabled' => true,
                'capabilities' => [
                    'function_calling' => true,
                ],
                'config' => [],
            ],
        ]);

        $chunks = iterator_to_array($service->generateMessage($model, $message), false);
        $toolCalls = array_values(array_filter(
            $chunks,
            static fn(object $part): bool => $part instanceof ToolCallPart
        ));
        $toolResults = array_values(array_filter(
            $chunks,
            static fn(object $part): bool => $part instanceof ToolResultPart
        ));

        self::assertCount(2, $requests);
        self::assertSame('auto', $requests[0]['tool_choice']);
        self::assertSame('generate_pdf', $requests[0]['tools'][0]['function']['name']);
        self::assertSame('generate_pdf', $toolCalls[0]->name);
        self::assertSame('PDF generated successfully.', $toolResults[0]->result);
        self::assertInstanceOf(UsagePart::class, $chunks[1]);
        self::assertInstanceOf(ToolResultPart::class, $chunks[2]);
    }

    public static function transientFailures(): iterable
    {
        yield 'provider error in the stream' => [false];
        // What OpenRouter did on 2026-09-21: the HTTP/2 stream reset before
        // any byte arrived.
        yield 'connection reset before headers' => [true];
    }

    /** @dataProvider transientFailures */
    public function testCustomMessageServiceRetriesTransientProviderStreamError(bool $networkReset): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, 'De quoi parle ce dossier ?');
        $model = new Model('openrouter/google/gemma-4-31b-it:free');
        $requests = [];

        $client = $this
            ->getMockBuilder(Client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['sendRequest'])
            ->getMock();

        $client
            ->expects(self::exactly(2))
            ->method('sendRequest')
            ->willReturnCallback(function (
                Model $sentModel,
                string $method,
                string $path,
                array $body
            ) use (&$requests, $networkReset): Response {
                $requests[] = $body;

                if (count($requests) === 1 && $networkReset) {
                    throw new class ('HTTP/2 stream 1 was not closed cleanly: PROTOCOL_ERROR (err 1)') extends \RuntimeException implements \Psr\Http\Client\NetworkExceptionInterface {
                        public function getRequest(): \Psr\Http\Message\RequestInterface
                        {
                            return new \Laminas\Diactoros\Request();
                        }
                    };
                }

                return count($requests) === 1
                    ? $this->streamingProviderErrorResponse()
                    : $this->streamingResponse();
            });

        $tools = $this->createMock(ToolCollection::class);
        $tools
            ->method('getSystemInstructionsForMessage')
            ->willReturn([]);
        $tools
            ->method('getToolsForMessage')
            ->willReturn(new \ArrayIterator([]));

        $service = $this->customMessageService($client, $tools, [
            [
                'custom' => true,
                'type' => 'llm',
                'key' => 'openrouter/google/gemma-4-31b-it:free',
                'name' => 'Gemma 4',
                'enabled' => true,
                'capabilities' => [
                    'function_calling' => true,
                ],
                'config' => [],
            ],
        ]);

        $chunks = iterator_to_array($service->generateMessage($model, $message), false);

        self::assertCount(2, $requests);
        self::assertSame('google/gemma-4-31b-it:free', $requests[0]['model']);
        self::assertInstanceOf(TextDeltaPart::class, $chunks[0]);
        self::assertSame('Hello', $chunks[0]->delta);
    }

    public function testStreamResponsePrefersRawProviderErrorMetadata(): void
    {
        $response = (new Response())->withBody(
            (new StreamFactory())->createStream(
                'data: ' . json_encode([
                    'error' => [
                        'message' => 'Provider returned error',
                        'code' => 429,
                        'metadata' => [
                            'raw' => 'google/gemma-4-31b-it:free is temporarily rate-limited upstream.',
                        ],
                    ],
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n\n"
            )
        );

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('temporarily rate-limited upstream');

        iterator_to_array(new StreamResponse($response), false);
    }

    public function testCustomMessageServiceReadsMessageLevelToolCalls(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, 'Genere un PDF.');
        $model = new Model('openrouter/deepseek/deepseek-v4-pro');
        $requests = [];
        $pdfTool = $this->customTool('PDF generated successfully.');

        $client = $this
            ->getMockBuilder(Client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['sendRequest'])
            ->getMock();

        $client
            ->expects(self::exactly(2))
            ->method('sendRequest')
            ->willReturnCallback(function (
                Model $sentModel,
                string $method,
                string $path,
                array $body
            ) use (&$requests): Response {
                $requests[] = $body;

                return count($requests) === 1
                    ? $this->streamingMessageToolCallResponse('generate_pdf', '{"content":"Hello"}')
                    : $this->answerStreamingResponse();
            });

        $tools = $this->createMock(ToolCollection::class);
        $tools
            ->method('getSystemInstructionsForMessage')
            ->willReturn([]);
        $tools
            ->method('getToolsForMessage')
            ->willReturn(new \ArrayIterator([
                'generate_pdf' => $pdfTool,
            ]));
        $tools
            ->expects(self::once())
            ->method('find')
            ->with('generate_pdf')
            ->willReturn($pdfTool);

        $service = $this->customMessageService($client, $tools, [
            [
                'custom' => true,
                'type' => 'llm',
                'key' => 'openrouter/deepseek/deepseek-v4-pro',
                'name' => 'Deepseek V4 Pro',
                'enabled' => true,
                'capabilities' => [
                    'function_calling' => true,
                ],
                'config' => [],
            ],
        ]);

        $chunks = iterator_to_array($service->generateMessage($model, $message), false);
        $toolCalls = array_values(array_filter(
            $chunks,
            static fn(object $part): bool => $part instanceof ToolCallPart
        ));
        $toolResults = array_values(array_filter(
            $chunks,
            static fn(object $part): bool => $part instanceof ToolResultPart
        ));

        self::assertSame('auto', $requests[0]['tool_choice']);
        self::assertSame('generate_pdf', $requests[0]['tools'][0]['function']['name']);
        self::assertSame('generate_pdf', $toolCalls[0]->name);
        self::assertSame('PDF generated successfully.', $toolResults[0]->result);
    }

    /** 04/10: resuming after a refused action, Gemini refused the whole request for a call replayed with « [] » as arguments. */
    public function testAReplayedCallWithoutArgumentsIsSentAsAnObject(): void
    {
        $arguments = new \ReflectionMethod(MessageService::class, 'arguments');
        self::assertSame('{}', $arguments->invoke(null, []));
        self::assertSame(['chemin' => '/api/threads/x', 'corps' => []], json_decode($arguments->invoke(null, ['chemin' => '/api/threads/x', 'corps' => []]), true));
    }

    /** 04/10: tools read, then a round with no text: the person saw nothing. One more request, without tools. */
    public function testATurnThatEndsWithoutTextIsAskedOnceForTheAnswer(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, 'Commente le premier projet.');
        $requests = [];
        $tool = $this->customTool('HTTP 200 {}');
        $client = $this->getMockBuilder(Client::class)->disableOriginalConstructor()->onlyMethods(['sendRequest'])->getMock();
        $client->expects(self::exactly(3))->method('sendRequest')
            ->willReturnCallback(function (Model $sentModel, string $method, string $path, array $body) use (&$requests): Response {
                $requests[] = $body;
                return match (count($requests)) {
                    1 => $this->streamingMessageToolCallResponse('generate_pdf', '{}'),
                    2 => $this->emptyStreamingResponse(),
                    default => $this->answerStreamingResponse(),
                };
            });
        $tools = $this->createMock(ToolCollection::class);
        $tools->method('getSystemInstructionsForMessage')->willReturn([]);
        $tools->method('getToolsForMessage')->willReturn(new \ArrayIterator(['generate_pdf' => $tool]));
        $tools->method('find')->willReturn($tool);
        $service = $this->customMessageService($client, $tools, [[
            'custom' => true, 'type' => 'llm', 'key' => 'openrouter/google/gemini-flash-latest', 'name' => 'Gemini Flash',
            'enabled' => true, 'capabilities' => ['function_calling' => true], 'config' => [],
        ]]);

        $chunks = iterator_to_array($service->generateMessage(new Model('openrouter/google/gemini-flash-latest'), $message), false);
        $text = implode('', array_map(static fn ($p) => $p instanceof \Ai\Domain\ValueObjects\Stream\TextDeltaPart ? $p->delta : '', $chunks));

        self::assertArrayNotHasKey('tools', $requests[2], 'the retry offers no tool');
        self::assertSame('user', end($requests[2]['messages'])['role']);
        self::assertSame('Terminé.', $text);
    }

    /** 28/10: a screenshot sent alone, without a word, never reached the model. */
    public function testAnImageSentWithoutTextStillReachesTheModel(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, '');
        $message->addFile(new ImageFileEntity(
            new Storage('cdn'),
            new ObjectKey('capture.webp'),
            new Url('https://example.test/capture.webp'),
            new Size(10),
            new Width(1280),
            new Height(720),
            new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        ));
        $requests = [];
        $client = $this->getMockBuilder(Client::class)->disableOriginalConstructor()->onlyMethods(['sendRequest'])->getMock();
        $client->method('sendRequest')
            ->willReturnCallback(function (Model $sentModel, string $method, string $path, array $body) use (&$requests): Response {
                $requests[] = $body;
                return $this->answerStreamingResponse();
            });
        $tools = $this->createMock(ToolCollection::class);
        $tools->method('getSystemInstructionsForMessage')->willReturn([]);
        $tools->method('getToolsForMessage')->willReturn(new \ArrayIterator([]));
        $service = $this->customMessageService($client, $tools, [[
            'custom' => true, 'type' => 'llm', 'key' => 'openrouter/google/gemini-flash-latest', 'name' => 'Gemini Flash',
            'enabled' => true, 'capabilities' => ['function_calling' => false], 'config' => [],
        ]]);

        iterator_to_array($service->generateMessage(new Model('openrouter/google/gemini-flash-latest'), $message), false);

        $turn = end($requests[0]['messages']);
        self::assertSame('user', $turn['role']);
        self::assertSame(['image_url'], array_column($turn['content'], 'type'));
    }

    public function testCustomMessageServiceDoesNotDropToolCallWithoutId(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, 'Genere un PDF.');
        $model = new Model('openrouter/deepseek/deepseek-v4-pro');
        $requests = [];
        $pdfTool = $this->customTool('PDF generated successfully.');

        $client = $this
            ->getMockBuilder(Client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['sendRequest'])
            ->getMock();

        $client
            ->expects(self::exactly(2))
            ->method('sendRequest')
            ->willReturnCallback(function (
                Model $sentModel,
                string $method,
                string $path,
                array $body
            ) use (&$requests): Response {
                $requests[] = $body;

                return count($requests) === 1
                    ? $this->streamingToolCallResponse('generate_pdf', '{"content":"Hello"}', null)
                    : $this->answerStreamingResponse();
            });

        $tools = $this->createMock(ToolCollection::class);
        $tools
            ->method('getSystemInstructionsForMessage')
            ->willReturn([]);
        $tools
            ->method('getToolsForMessage')
            ->willReturn(new \ArrayIterator([
                'generate_pdf' => $pdfTool,
            ]));
        $tools
            ->expects(self::once())
            ->method('find')
            ->with('generate_pdf')
            ->willReturn($pdfTool);

        $service = $this->customMessageService($client, $tools, [
            [
                'custom' => true,
                'type' => 'llm',
                'key' => 'openrouter/deepseek/deepseek-v4-pro',
                'name' => 'Deepseek V4 Pro',
                'enabled' => true,
                'capabilities' => [
                    'function_calling' => true,
                ],
                'config' => [],
            ],
        ]);

        $chunks = iterator_to_array($service->generateMessage($model, $message), false);
        $followUpPayload = json_encode($requests[1], JSON_THROW_ON_ERROR);
        $toolCalls = array_values(array_filter(
            $chunks,
            static fn(object $part): bool => $part instanceof ToolCallPart
        ));
        $toolResults = array_values(array_filter(
            $chunks,
            static fn(object $part): bool => $part instanceof ToolResultPart
        ));

        self::assertSame('auto', $requests[0]['tool_choice']);
        self::assertSame('generate_pdf', $requests[0]['tools'][0]['function']['name']);
        self::assertSame('generate_pdf', $toolCalls[0]->name);
        self::assertSame('PDF generated successfully.', $toolResults[0]->result);
        self::assertStringContainsString('call_generate_pdf_0', $followUpPayload);
    }

    public function testCustomMessageServiceKeepsToolCallWhenChunkContentIsNull(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, 'Genere un PDF.');
        $model = new Model('openrouter/deepseek/deepseek-v4-pro');
        $requests = [];
        $pdfTool = $this->customTool('PDF generated successfully.');

        $client = $this
            ->getMockBuilder(Client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['sendRequest'])
            ->getMock();

        $client
            ->expects(self::exactly(2))
            ->method('sendRequest')
            ->willReturnCallback(function (
                Model $sentModel,
                string $method,
                string $path,
                array $body
            ) use (&$requests): Response {
                $requests[] = $body;

                return count($requests) === 1
                    ? $this->streamingNullContentToolCallResponse('generate_pdf', '{"content":"Hello"}')
                    : $this->answerStreamingResponse();
            });

        $tools = $this->createMock(ToolCollection::class);
        $tools
            ->method('getSystemInstructionsForMessage')
            ->willReturn([]);
        $tools
            ->method('getToolsForMessage')
            ->willReturn(new \ArrayIterator([
                'generate_pdf' => $pdfTool,
            ]));
        $tools
            ->expects(self::once())
            ->method('find')
            ->with('generate_pdf')
            ->willReturn($pdfTool);

        $service = $this->customMessageService($client, $tools, [
            [
                'custom' => true,
                'type' => 'llm',
                'key' => 'openrouter/deepseek/deepseek-v4-pro',
                'name' => 'Deepseek V4 Pro',
                'enabled' => true,
                'capabilities' => [
                    'function_calling' => true,
                ],
                'config' => [],
            ],
        ]);

        $chunks = iterator_to_array($service->generateMessage($model, $message), false);
        $toolCalls = array_values(array_filter(
            $chunks,
            static fn(object $part): bool => $part instanceof ToolCallPart
        ));
        $toolResults = array_values(array_filter(
            $chunks,
            static fn(object $part): bool => $part instanceof ToolResultPart
        ));

        self::assertSame('auto', $requests[0]['tool_choice']);
        self::assertSame('generate_pdf', $toolCalls[0]->name);
        self::assertSame('PDF generated successfully.', $toolResults[0]->result);
    }

    public function testCustomMessageServiceExecutesDeepseekDsmlReasoningToolCall(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, 'Genere un PDF.');
        $model = new Model('openrouter/deepseek/deepseek-v4-pro');
        $requests = [];
        $pdfTool = $this->customTool('PDF generated successfully.');

        $client = $this
            ->getMockBuilder(Client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['sendRequest'])
            ->getMock();

        $client
            ->expects(self::exactly(2))
            ->method('sendRequest')
            ->willReturnCallback(function (
                Model $sentModel,
                string $method,
                string $path,
                array $body
            ) use (&$requests): Response {
                $requests[] = $body;

                return count($requests) === 1
                    ? $this->streamingDsmlReasoningToolCallResponse()
                    : $this->answerStreamingResponse();
            });

        $tools = $this->createMock(ToolCollection::class);
        $tools
            ->method('getSystemInstructionsForMessage')
            ->willReturn([]);
        $tools
            ->method('getToolsForMessage')
            ->willReturn(new \ArrayIterator([
                'generate_pdf' => $pdfTool,
            ]));
        $tools
            ->expects(self::once())
            ->method('find')
            ->with('generate_pdf')
            ->willReturn($pdfTool);

        $service = $this->customMessageService($client, $tools, [
            [
                'custom' => true,
                'type' => 'llm',
                'key' => 'openrouter/deepseek/deepseek-v4-pro',
                'name' => 'Deepseek V4 Pro',
                'enabled' => true,
                'capabilities' => [
                    'function_calling' => true,
                ],
                'config' => [],
            ],
        ]);

        $chunks = iterator_to_array($service->generateMessage($model, $message), false);
        $toolCalls = array_values(array_filter(
            $chunks,
            static fn(object $part): bool => $part instanceof ToolCallPart
        ));
        $toolResults = array_values(array_filter(
            $chunks,
            static fn(object $part): bool => $part instanceof ToolResultPart
        ));

        self::assertSame('auto', $requests[0]['tool_choice']);
        self::assertCount(1, $toolCalls);
        self::assertCount(1, $toolResults);
        self::assertSame('generate_pdf', $toolCalls[0]->name);
        self::assertSame(['content' => 'LIVE PDF OK', 'title' => 'Test PDF'], $toolCalls[0]->params);
        self::assertSame('PDF generated successfully.', $toolResults[0]->result);
    }

    public function testCustomMessageServiceExecutesMultipleToolCallsBeforeFollowUp(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, 'Cree un PDF et un document.');
        $model = new Model('openrouter/deepseek/deepseek-v4-pro');
        $requests = [];
        $pdfTool = $this->customTool('PDF ready.');
        $documentTool = $this->customTool('Document ready.');

        $client = $this
            ->getMockBuilder(Client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['sendRequest'])
            ->getMock();

        $client
            ->expects(self::exactly(2))
            ->method('sendRequest')
            ->willReturnCallback(function (
                Model $sentModel,
                string $method,
                string $path,
                array $body
            ) use (&$requests): Response {
                $requests[] = $body;

                return count($requests) === 1
                    ? $this->streamingToolCallsResponse([
                        ['id' => 'call_pdf', 'name' => 'generate_pdf', 'arguments' => '{"content":"PDF"}'],
                        ['id' => 'call_doc', 'name' => 'generate_document', 'arguments' => '{"content":"DOC"}'],
                    ])
                    : $this->answerStreamingResponse();
            });

        $tools = $this->createMock(ToolCollection::class);
        $tools
            ->method('getSystemInstructionsForMessage')
            ->willReturn([]);
        $tools
            ->method('getToolsForMessage')
            ->willReturn(new \ArrayIterator([
                'generate_pdf' => $pdfTool,
                'generate_document' => $documentTool,
            ]));
        $tools
            ->expects(self::exactly(2))
            ->method('find')
            ->willReturnMap([
                ['generate_pdf', $pdfTool],
                ['generate_document', $documentTool],
            ]);

        $service = $this->customMessageService($client, $tools, [
            [
                'custom' => true,
                'type' => 'llm',
                'key' => 'openrouter/deepseek/deepseek-v4-pro',
                'name' => 'Deepseek V4 Pro',
                'enabled' => true,
                'capabilities' => [
                    'function_calling' => true,
                ],
                'config' => [],
            ],
        ]);

        $chunks = iterator_to_array($service->generateMessage($model, $message), false);
        $toolCalls = array_values(array_filter(
            $chunks,
            static fn(object $part): bool => $part instanceof ToolCallPart
        ));
        $toolResults = array_values(array_filter(
            $chunks,
            static fn(object $part): bool => $part instanceof ToolResultPart
        ));

        self::assertCount(2, $requests);
        self::assertSame('generate_pdf', $toolCalls[0]->name);
        self::assertSame('PDF ready.', $toolResults[0]->result);
        self::assertSame('generate_document', $toolCalls[1]->name);
        self::assertSame('Document ready.', $toolResults[1]->result);
    }

    public function testCostCalculatorUsesFusionSpecificRates(): void
    {
        $registry = $this->registry([
            [
                'key' => 'openrouter',
                'models' => [
                    [
                        'key' => 'openrouter/fusion:general-budget',
                        'rates' => [
                            [
                                'key' => 'openrouter/fusion:general-budget-input',
                                'type' => 'input',
                                'unit' => 'token',
                            ],
                            [
                                'key' => 'openrouter/fusion:general-budget-output',
                                'type' => 'output',
                                'unit' => 'token',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $calculator = new CostCalculator($registry, [
            'openrouter/fusion:general-budget-input' => 0.25,
            'openrouter/fusion:general-budget-output' => 0.75,
        ]);

        self::assertEquals(
            2.5,
            $calculator
                ->calculate(
                    10,
                    new Model('openrouter/fusion:general-budget'),
                    CostCalculator::INPUT
                )
                ->value
        );

        self::assertEquals(
            7.5,
            $calculator
                ->calculate(
                    10,
                    new Model('openrouter/fusion:general-budget'),
                    CostCalculator::OUTPUT
                )
                ->value
        );
    }

    public function testWorkspaceAccessRequiresFusionToBeEnabledAndGranted(): void
    {
        $model = [
            'key' => 'openrouter/fusion:general-budget',
            'name' => 'Fusion Budget',
            'type' => 'llm',
            'enabled' => true,
        ];

        $service = new WorkspaceModelAccessService($this->registry([
            [
                'key' => 'openrouter',
                'name' => 'OpenRouter',
                'models' => [$model],
            ],
        ]));

        self::assertSame(
            ['openrouter/fusion:general-budget'],
            $service->getAccessibleKeys(
                $this->workspaceWithPlanModels([
                    'openrouter/fusion:general-budget' => true,
                ]),
                'llm'
            )
        );

        self::assertSame(
            [],
            $service->getAccessibleKeys(
                $this->workspaceWithPlanModels([
                    'openrouter/fusion:general-budget' => false,
                ]),
                'llm'
            )
        );

        $disabledService = new WorkspaceModelAccessService($this->registry([
            [
                'key' => 'openrouter',
                'name' => 'OpenRouter',
                'models' => [
                    [
                        ...$model,
                        'enabled' => false,
                    ],
                ],
            ],
        ]));

        self::assertSame(
            [],
            $disabledService->getAccessibleKeys(
                $this->workspaceWithPlanModels([
                    'openrouter/fusion:general-budget' => true,
                ]),
                'llm'
            )
        );

        // 15/10: an Agent's direct model may be off for the chat and still run, if the plan grants it.
        $granted = $this->workspaceWithPlanModels(['openrouter/fusion:general-budget' => true]);
        self::assertFalse($disabledService->isAccessible($granted, 'openrouter/fusion:general-budget'));
        self::assertTrue($disabledService->isAccessible($granted, 'openrouter/fusion:general-budget', offStillRuns: true));
        self::assertFalse($disabledService->isAccessible(
            $this->workspaceWithPlanModels(['openrouter/fusion:general-budget' => false]),
            'openrouter/fusion:general-budget',
            offStillRuns: true,
        ));
    }

    public function testClaudeCachesTheSystemPromptAndCachedTokensAreBilledAtTheirPrice(): void
    {
        $helper = new Helper();
        $body = $helper->prepareChatCompletionsBody(new Model('openrouter/anthropic/claude-sonnet-5.5'), ['messages' => [
            ['role' => 'system', 'content' => 'Rules'],
            ['role' => 'user', 'content' => 'Hi'],
        ]], []);
        self::assertSame([['type' => 'text', 'text' => 'Rules', 'cache_control' => ['type' => 'ephemeral']]], $body['messages'][0]['content']);
        self::assertSame('Hi', $body['messages'][1]['content']);

        // GPT caches on its own: its system prompt stays a plain string.
        $gpt = $helper->prepareChatCompletionsBody(new Model('openrouter/openai/gpt-6-luna'), ['messages' => [['role' => 'system', 'content' => 'Rules']]], []);
        self::assertSame('Rules', $gpt['messages'][0]['content']);

        // 100 000 tokens of which 90 000 read from the cache and 5 000 written to it.
        $usage = json_decode('{"prompt_tokens":100000,"prompt_tokens_details":{"cached_tokens":90000,"cache_write_tokens":5000}}');
        self::assertEqualsWithDelta(5000 + 9000 + 6250, $helper->billableInputTokens($usage, 'anthropic/claude-sonnet-5.5'), 0.01);
        self::assertEqualsWithDelta(5000 + 22500 + 5000, $helper->billableInputTokens($usage, 'x-ai/grok-4.7'), 0.01);
        self::assertEqualsWithDelta(1200, $helper->billableInputTokens(json_decode('{"prompt_tokens":1200}'), 'openai/gpt-6-luna'), 0.01);
    }

    public function testTheProviderTheAdminNamedLeadsOpenRoutersRouting(): void
    {
        $helper = new Helper();
        $body = $helper->prepareChatCompletionsBody(new Model('openrouter/anthropic/claude-sonnet-5.5'), ['messages' => []], ['config' => ['provider' => 'Anthropic']]);
        self::assertSame('anthropic/claude-sonnet-5.5', $body['model']);
        self::assertSame(['order' => ['Anthropic'], 'allow_fallbacks' => true], $body['provider']);

        // Another OpenAI-compatible server is not sent OpenRouter's field.
        $local = $helper->prepareChatCompletionsBody(new Model('ollama/llama'), ['messages' => []], ['config' => ['provider' => 'Meta']]);
        self::assertArrayNotHasKey('provider', $local);
    }

    public function testRegistrySeedsFusionModelsIntoOpenRouterCustomService(): void
    {
        $root = $this->createRegistryRoot([
            [
                'key' => 'openrouter',
                'name' => 'OpenRouter',
                'custom' => true,
                'server' => 'https://openrouter.ai/api/v1',
                'models' => [
                    [
                        'custom' => true,
                        'type' => 'llm',
                        'key' => 'openrouter/openai/gpt-5.1',
                        'name' => 'GPT 5.1',
                        'enabled' => true,
                    ],
                ],
            ],
        ]);

        $registry = new ModelRegistry(
            $this->createMock(AssetHelper::class),
            $root,
            $this->registryCipher(),
        );

        $service = $registry['directory'][0];
        $models = array_column($service['models'], null, 'key');

        self::assertArrayHasKey('openrouter/fusion:general-budget', $models);
        self::assertArrayHasKey('openrouter/fusion:general-high', $models);
        self::assertSame(
            'openrouter/fusion',
            $models['openrouter/fusion:general-budget']['config']['openrouter_model']
        );
        self::assertSame(
            'general-high',
            $models['openrouter/fusion:general-high']['config']['fusion_preset']
        );
        self::assertFalse($models['openrouter/fusion:general-budget']['enabled']);
        self::assertTrue($models['openrouter/fusion:general-high']['config']['premium']);
        self::assertTrue($models['openrouter/fusion:general-high']['capabilities']['streaming']);
        self::assertFalse($models['openrouter/fusion:general-high']['capabilities']['function_calling']);
    }

    public function testUpdateModelApiPersistsCustomFusionPanelConfig(): void
    {
        $root = $this->createRegistryRoot([
            [
                'key' => 'openrouter',
                'name' => 'OpenRouter',
                'custom' => true,
                'server' => 'https://openrouter.ai/api/v1',
                'models' => [
                    [
                        'custom' => true,
                        'type' => 'llm',
                        'key' => 'openrouter/openai/gpt-5.1',
                        'name' => 'GPT 5.1',
                        'enabled' => true,
                    ],
                ],
            ],
        ]);

        $registry = new ModelRegistry(
            $this->createMock(AssetHelper::class),
            $root,
            $this->registryCipher(),
        );

        $validator = $this->createMock(Validator::class);
        $validator
            ->expects(self::once())
            ->method('validateRequest');

        $response = (new UpdateModelApi($validator, $registry))->handle(
            (new ServerRequest())->withParsedBody([
                'service' => 'openrouter',
                'model' => 'openrouter/fusion:general-budget',
                'config' => [
                    'fusion_mode' => 'custom',
                    'fusion_preset' => 'general-budget',
                    'fusion_analysis_models' => [
                        'openai/gpt-5.1',
                        'google/gemini-pro-latest',
                        '',
                    ],
                    'fusion_judge_model' => 'anthropic/claude-opus-latest',
                    'fusion_max_tool_calls' => 20,
                ],
            ])
        );

        $updated = json_decode((string) $response->getBody(), true);
        $config = $updated['config'];

        self::assertSame('openrouter/fusion', $config['openrouter_model']);
        self::assertSame('custom', $config['fusion_mode']);
        self::assertSame(
            [
                'openai/gpt-5.1',
                'google/gemini-pro-latest',
            ],
            $config['fusion_analysis_models']
        );
        self::assertSame('anthropic/claude-opus-latest', $config['fusion_judge_model']);
        self::assertSame(16, $config['fusion_max_tool_calls']);
        self::assertArrayNotHasKey('fusion_preset', $config);
        self::assertTrue($config['premium']);

        $reloaded = new ModelRegistry(
            $this->createMock(AssetHelper::class),
            $root,
            $this->registryCipher(),
        );
        $models = array_column($reloaded['directory'][0]['models'], null, 'key');

        self::assertSame(
            [
                'openai/gpt-5.1',
                'google/gemini-pro-latest',
            ],
            $models['openrouter/fusion:general-budget']['config']['fusion_analysis_models']
        );
    }

    /**
     * @param array<int,array<string,mixed>> $services
     */
    private function registry(array $services): ModelRegistry
    {
        $registry = $this
            ->getMockBuilder(ModelRegistry::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['offsetExists', 'offsetGet'])
            ->getMock();

        $registry
            ->method('offsetExists')
            ->with('directory')
            ->willReturn(true);

        $registry
            ->method('offsetGet')
            ->with('directory')
            ->willReturn($services);

        return $registry;
    }

    private function registryCipher(): ModelRegistrySecretCipher
    {
        return new ModelRegistrySecretCipher(
            InMemoryKeyEncryptionKeyProvider::oneVersion(),
        );
    }

    /**
     * @param array<string,bool> $models
     */
    private function workspaceWithPlanModels(array $models): WorkspaceEntity
    {
        $plan = $this->createMock(PlanSnapshotEntity::class);
        $plan
            ->method('getConfig')
            ->willReturn(new PlanConfig([
                'models' => $models,
            ]));

        $subscription = $this->createMock(SubscriptionEntity::class);
        $subscription
            ->method('getPlan')
            ->willReturn($plan);

        $workspace = $this
            ->getMockBuilder(WorkspaceEntity::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getSubscription'])
            ->getMock();

        $workspace
            ->method('getSubscription')
            ->willReturn($subscription);

        return $workspace;
    }

    /**
     * @param array<int,array<string,mixed>> $models
     */
    private function customMessageService(
        Client $client,
        ToolCollection $tools,
        array $models
    ): MessageService {
        $tokenizer = $this
            ->getMockBuilder(Gpt3Tokenizer::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['count'])
            ->getMock();
        $tokenizer
            ->method('count')
            ->willReturn(3);

        $calculator = $this->createMock(CostCalculator::class);
        $calculator
            ->method('calculate')
            ->willReturn(new CreditCount(0));

        return new MessageService(
            $client,
            $tokenizer,
            $calculator,
            $this->createMock(FileService::class),
            $tools,
            new PersonalizationBuilder(),
            new Helper(),
            $this->registry([
                [
                    'key' => 'openrouter',
                    'custom' => true,
                    'models' => $models,
                ],
            ])
        );
    }

    private function assertCustomReasoningPayload(
        mixed $profile,
        ?array $params,
        ?string $expectedEffort
    ): void {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, 'Analyse this request.');
        $model = new Model('openrouter/anthropic/claude-fable-latest');

        $client = $this
            ->getMockBuilder(Client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['sendRequest'])
            ->getMock();
        $client
            ->expects(self::once())
            ->method('sendRequest')
            ->with(
                $model,
                'POST',
                '/chat/completions',
                self::callback(function (array $body) use ($expectedEffort): bool {
                    self::assertSame(
                        'anthropic/claude-fable-latest',
                        $body['model']
                    );

                    if ($expectedEffort === null) {
                        self::assertArrayNotHasKey('reasoning_effort', $body);
                    } else {
                        self::assertSame(
                            $expectedEffort,
                            $body['reasoning_effort'] ?? null
                        );
                    }

                    return true;
                })
            )
            ->willReturn($this->streamingResponse());

        $tools = $this->createMock(ToolCollection::class);
        $tools
            ->method('getSystemInstructionsForMessage')
            ->willReturn([]);

        $service = $this->customMessageService($client, $tools, [
            [
                'custom' => true,
                'type' => 'llm',
                'key' => 'openrouter/anthropic/claude-fable-latest',
                'name' => 'Claude Fable Latest',
                'enabled' => true,
                'capabilities' => [
                    'streaming' => true,
                    'function_calling' => false,
                    'reasoning' => $profile,
                ],
                'config' => [],
            ],
        ]);

        $chunks = iterator_to_array(
            $service->generateMessage($model, $message, $params),
            false
        );

        self::assertNotEmpty($chunks);
        self::assertInstanceOf(TextDeltaPart::class, $chunks[0]);
    }

    private function customTool(string $content): ToolInterface
    {
        return new class ($content) implements ToolInterface {
            public function __construct(private string $content)
            {
            }

            public function isEnabled(): bool
            {
                return true;
            }

            public function getDescription(): string
            {
                return 'Test tool';
            }

            public function getDefinitions(): array
            {
                return [
                    'type' => 'object',
                    'properties' => [],
                ];
            }

            public function call(
                ConversationEntity $conversation,
                WorkspaceEntity $workspace,
                UserEntity $user,
                ?VectorSearchContextInterface $assistant = null,
                ?array $params = null,
            ): CallResponse {
                return new CallResponse($this->content, new CreditCount(0));
            }

            public function getSystemInstructions(?\Ai\Domain\Entities\MessageEntity $message = null): ?string
            {
                return null;
            }
        };
    }

    private function streamingResponse(): Response
    {
        return (new Response())->withBody(
            (new StreamFactory())->createStream(
                "data: {\"choices\":[{\"delta\":{\"content\":\"Hello\"}}],\"usage\":{\"prompt_tokens\":2,\"completion_tokens\":3}}\n\n"
                . "data: [DONE]\n\n"
            )
        );
    }

    private function streamingToolCallResponse(
        string $name,
        string $arguments = '{}',
        ?string $id = 'call_1'
    ): Response {
        $call = [
            'index' => 0,
            'type' => 'function',
            'function' => [
                'name' => $name,
                'arguments' => $arguments,
            ],
        ];

        if ($id !== null) {
            $call['id'] = $id;
        }

        return (new Response())->withBody(
            (new StreamFactory())->createStream(
                'data: ' . json_encode([
                    'choices' => [
                        [
                            'delta' => [
                                'tool_calls' => [$call],
                            ],
                        ],
                    ],
                    'usage' => [
                        'prompt_tokens' => 2,
                        'completion_tokens' => 3,
                    ],
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n\n"
                . "data: [DONE]\n\n"
            )
        );
    }

    private function streamingMessageToolCallResponse(
        string $name,
        string $arguments = '{}'
    ): Response {
        return (new Response())->withBody(
            (new StreamFactory())->createStream(
                'data: ' . json_encode([
                    'choices' => [
                        [
                            'message' => [
                                'tool_calls' => [
                                    [
                                        'id' => 'call_1',
                                        'type' => 'function',
                                        'function' => [
                                            'name' => $name,
                                            'arguments' => $arguments,
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'usage' => [
                        'prompt_tokens' => 2,
                        'completion_tokens' => 3,
                    ],
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n\n"
                . "data: [DONE]\n\n"
            )
        );
    }

    private function streamingNullContentToolCallResponse(
        string $name,
        string $arguments = '{}'
    ): Response {
        return (new Response())->withBody(
            (new StreamFactory())->createStream(
                'data: ' . json_encode([
                    'choices' => [
                        [
                            'delta' => [
                                'content' => null,
                                'role' => 'assistant',
                                'tool_calls' => [
                                    [
                                        'index' => 0,
                                        'id' => 'call_1',
                                        'type' => 'function',
                                        'function' => [
                                            'name' => $name,
                                            'arguments' => '',
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n\n"
                . 'data: ' . json_encode([
                    'choices' => [
                        [
                            'delta' => [
                                'content' => null,
                                'role' => 'assistant',
                                'tool_calls' => [
                                    [
                                        'index' => 0,
                                        'function' => [
                                            'arguments' => $arguments,
                                        ],
                                    ],
                                ],
                            ],
                            'finish_reason' => 'tool_calls',
                        ],
                    ],
                    'usage' => [
                        'prompt_tokens' => 2,
                        'completion_tokens' => 3,
                    ],
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n\n"
                . "data: [DONE]\n\n"
            )
        );
    }

    private function streamingDsmlReasoningToolCallResponse(): Response
    {
        return (new Response())->withBody(
            (new StreamFactory())->createStream(
                'data: ' . json_encode([
                    'choices' => [
                        [
                            'delta' => [
                                'content' => '',
                                'role' => 'assistant',
                                'reasoning' => "Response\n\n"
                                    . "<｜DSML｜tool_calls>\n"
                                    . "<｜DSML｜invoke name=\"generate_pdf\">\n"
                                    . "<｜DSML｜parameter name=\"content\" string=\"true\">LIVE PDF OK</｜DSML｜parameter>\n"
                                    . "<｜DSML｜parameter name=\"title\" string=\"true\">Test PDF</｜DSML｜parameter>\n"
                                    . "</｜DSML｜invoke>\n"
                                    . "</｜DSML｜tool_calls>",
                            ],
                            'finish_reason' => 'tool_calls',
                        ],
                    ],
                    'usage' => [
                        'prompt_tokens' => 2,
                        'completion_tokens' => 3,
                    ],
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n"
                . "data: [DONE]\n\n"
            )
        );
    }

    /**
     * @param array<int,array{id:string,name:string,arguments:string}> $calls
     */
    private function streamingToolCallsResponse(array $calls): Response
    {
        return (new Response())->withBody(
            (new StreamFactory())->createStream(
                'data: ' . json_encode([
                    'choices' => [
                        [
                            'delta' => [
                                'tool_calls' => array_map(
                                    fn(array $call, int $index): array => [
                                        'id' => $call['id'],
                                        'index' => $index,
                                        'type' => 'function',
                                        'function' => [
                                            'name' => $call['name'],
                                            'arguments' => $call['arguments'],
                                        ],
                                    ],
                                    $calls,
                                    array_keys($calls)
                                ),
                            ],
                        ],
                    ],
                    'usage' => [
                        'prompt_tokens' => 2,
                        'completion_tokens' => 3,
                    ],
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n\n"
                . "data: [DONE]\n\n"
            )
        );
    }

    private function answerStreamingResponse(): Response
    {
        return (new Response())->withBody((new StreamFactory())->createStream(
            'data: ' . json_encode(['choices' => [['delta' => ['content' => 'Terminé.']]]], JSON_THROW_ON_ERROR) . "

"
            . "data: [DONE]

"
        ));
    }

    private function emptyStreamingResponse(): Response
    {
        return (new Response())->withBody(
            (new StreamFactory())->createStream("data: [DONE]\n\n")
        );
    }

    private function streamingProviderErrorResponse(): Response
    {
        return (new Response())->withBody(
            (new StreamFactory())->createStream(
                'data: ' . json_encode([
                    'error' => [
                        'message' => 'Provider returned error',
                        'type' => 'provider_error',
                        'code' => 'provider_error',
                        'metadata' => [
                            'raw' => 'google/gemma-4-31b-it:free is temporarily rate-limited upstream.',
                        ],
                    ],
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n\n"
                . "data: [DONE]\n\n"
            )
        );
    }

    private function chatCompletionResponse(): Response
    {
        return (new Response())->withBody(
            (new StreamFactory())->createStream(json_encode([
                'choices' => [
                    [
                        'message' => [
                            'content' => 'Hello from Fusion',
                        ],
                    ],
                ],
                'usage' => [
                    'prompt_tokens' => 2,
                    'completion_tokens' => 3,
                ],
            ], JSON_THROW_ON_ERROR))
        );
    }

    /**
     * @param array<int,array<string,mixed>> $directory
     */
    private function createRegistryRoot(array $directory): string
    {
        $root = sys_get_temp_dir() . '/avatawork-fusion-registry-' . bin2hex(random_bytes(6));
        $registryDir = $root . '/config/registry';

        mkdir($registryDir, 0777, true);
        file_put_contents(
            $registryDir . '/base.json',
            json_encode([
                'directory' => $directory,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );

        return $root;
    }
}
