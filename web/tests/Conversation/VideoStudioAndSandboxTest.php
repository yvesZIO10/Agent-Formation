<?php

declare(strict_types=1);

namespace Tests\Conversation;

use Ai\Domain\Entities\AiModelEntity;
use Conversation\Application\ConversationTurns;
use Conversation\Application\Tools\Draft2dVideoTool;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Infrastructure\ClaudeStreamReader;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Presentation\Resources\Api\ConversationResource;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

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
        self::assertSame('2026-11-25T12:00:00+00:00', $reader->containerExpiresAt()?->format(DATE_ATOM));
    }

    public function testConversationEntityRespectsContainerExpiryMargin(): void
    {
        $ws = $this->createMock(WorkspaceEntity::class);
        $user = $this->createMock(UserEntity::class);
        $conv = new ConversationEntity($ws, $user, 'Test');

        $now = new DateTimeImmutable('2026-11-25T10:00:00Z');
        $conv->rememberContainer('container_live', new DateTimeImmutable('2026-11-25T10:20:00Z'));
        self::assertSame('container_live', $conv->getActiveContainerId($now));

        $conv->rememberContainer('container_expiring', new DateTimeImmutable('2026-11-25T10:00:15Z'));
        self::assertNull($conv->getActiveContainerId($now));

        $conv->clearContainer();
        self::assertNull($conv->getActiveContainerId($now));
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

    public function testValidateHtmlAcceptsPureWindowSeekAndBlocksExternalUrls(): void
    {
        Draft2dVideoTool::validateHtml('<!DOCTYPE html><html><body><canvas id="c"></canvas><script>window.seek = (t) => {};</script></body></html>');
        self::assertTrue(true);

        $this->expectException(RuntimeException::class);
        Draft2dVideoTool::validateHtml('<!DOCTYPE html><html><head><link href="https://fonts.googleapis.com/css2?family=Inter" rel="stylesheet"></head><body><script>window.seek=()=>{};</script></body></html>');
    }
}
