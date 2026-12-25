<?php

declare(strict_types=1);

namespace Tests\Conversation;

use Ai\Domain\Entities\AiModelEntity;
use Conversation\Application\ConversationTurns;
use Conversation\Infrastructure\ClaudeStreamReader;
use PHPUnit\Framework\TestCase;
use Presentation\Resources\Api\ConversationResource;

final class VideoStudioAndSandboxTest extends TestCase
{
    public function testStreamReaderCapturesContainerMetadata(): void
    {
        $reader = new ClaudeStreamReader(static function (string $t): void {});
        $sse = implode("\n\n", [
            'event: message_start' . "\n" . 'data: ' . json_encode([
                'type' => 'message_start',
                'message' => [
                    'usage' => ['input_tokens' => 120, 'output_tokens' => 0],
                    'container' => ['id' => 'container_01ABCxyz', 'expires_at' => '2026-11-25T12:00:00Z'],
                ],
            ]),
            'event: message_delta' . "\n" . 'data: ' . json_encode([
                'type' => 'message_delta',
                'delta' => ['stop_reason' => 'end_turn'],
                'usage' => ['output_tokens' => 42],
            ]),
        ]) . "\n\n";

        $reader->read([$sse]);

        self::assertSame('container_01ABCxyz', $reader->containerId());
    }

    public function testMaxTokensBudgetScalesByModel(): void
    {
        $opus = $this->createMock(AiModelEntity::class);
        $opus->method('getProvider')->willReturn('anthropic');
        $opus->method('getModelKey')->willReturn('claude-opus-5-5');
        self::assertSame(64000, ConversationTurns::maxTokensFor($opus));

        $haiku = $this->createMock(AiModelEntity::class);
        $haiku->method('getProvider')->willReturn('anthropic');
        $haiku->method('getModelKey')->willReturn('claude-haiku-5-5');
        self::assertSame(32000, ConversationTurns::maxTokensFor($haiku));

        $or = $this->createMock(AiModelEntity::class);
        $or->method('getProvider')->willReturn('openrouter');
        $or->method('getModelKey')->willReturn('openai/gpt-5');
        self::assertSame(16000, ConversationTurns::maxTokensFor($or));
    }

    public function testExtractMetadataHarvestsSandboxGeneratedFiles(): void
    {
        $blocks = [
            [
                'type' => 'server_tool_use',
                'id' => 'srvtoolu_1',
                'name' => 'bash_code_execution',
                'input' => ['command' => 'echo hi > $OUTPUT_DIR/demo.mp4'],
            ],
            [
                'type' => 'bash_code_execution_tool_result',
                'tool_use_id' => 'srvtoolu_1',
                'content' => [
                    'return_code' => 0,
                    'stdout' => 'done',
                    'stderr' => '',
                    'content' => [
                        ['type' => 'bash_code_execution_output', 'file_id' => 'file_011CNha8iCJcU1wXNR6q4V8w', 'filename' => 'demo.mp4', 'mime_type' => 'video/mp4'],
                    ],
                ],
            ],
        ];
        $meta = ConversationResource::extractMetadata($blocks);
        self::assertCount(1, $meta['generated_files']);
        self::assertSame('file_011CNha8iCJcU1wXNR6q4V8w', $meta['generated_files'][0]['file_id']);
        $views = ConversationResource::generatedFileViews('ws-1', 'conv-1', $meta['generated_files']);
        self::assertSame('/api/workspaces/ws-1/conversations/conv-1/generated-files/file_011CNha8iCJcU1wXNR6q4V8w', $views[0]['url']);
    }
}
