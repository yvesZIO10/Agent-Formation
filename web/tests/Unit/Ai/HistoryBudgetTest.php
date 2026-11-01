<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\TextPart;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Infrastructure\Services\Anthropic\MessageHistoryBuilder as AnthropicHistory;
use Ai\Infrastructure\Services\OpenAi\MessageHistoryBuilder as OpenAiHistory;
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
use Gioni06\Gpt3Tokenizer\Gpt3TokenizerConfig;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;

/**
 * The OpenAI/xAI history had no bound: every turn of a long thread was
 * re-sent, every image re-encoded in base64 each time, and a text-only
 * model received images it could not accept (a permanent 400). Anthropic's
 * truncation could keep a tool_result while dropping its tool_use.
 */
final class HistoryBudgetTest extends TestCase
{
    public function testOpenAiHistoryKeepsTheNewestTurnsOnly(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $model = new Model('test-chat-model');

        $last = null;
        for ($i = 1; $i <= 30; $i++) {
            $last = MessageEntity::userMessage($conversation, new Content("turn $i"), $user, $model, new CreditCount(0), $last);
        }

        $input = (new OpenAiHistory($this->createMock(FileService::class)))->buildInput($last, maxMessages: 20);
        $texts = array_map(fn(array $item): string => $item['content'][0]['text'], $input);

        self::assertCount(20, $input);
        self::assertSame('turn 11', $texts[0], 'the oldest turns are the ones dropped');
        self::assertSame('turn 30', $texts[19]);
    }

    public function testOpenAiHistoryInlinesTheNewestImagesOnlyAndNoneForATextModel(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $model = new Model('test-chat-model');
        $fs = $this->createMock(FileService::class);
        $fs->method('getFileContents')->willReturn('png-bytes');

        $last = null;
        for ($i = 1; $i <= 4; $i++) {
            $last = MessageEntity::userMessage($conversation, new Content("photo $i"), $user, $model, new CreditCount(0), $last);
            $last->addFile($this->image("img$i.png"));
        }

        $input = (new OpenAiHistory($fs))->buildInput($last, maxImages: 2);
        $imagesPerTurn = array_map(
            fn(array $item): int => count(array_filter($item['content'], fn($b) => $b['type'] === 'input_image')),
            $input
        );
        // Four turns, one image each: only the two newest keep theirs.
        self::assertSame([0, 0, 1, 1], $imagesPerTurn);

        $textOnly = (new OpenAiHistory($fs))->buildInput($last, withImages: false);
        self::assertStringNotContainsString('input_image', json_encode($textOnly, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('photo 4', json_encode($textOnly, JSON_THROW_ON_ERROR));
    }

    public function testAnthropicTruncationNeverStrandsAToolResult(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $model = new Model('test-chat-model');

        $question = Fixtures::userMessage($conversation, $user, 'What time is it?');
        // A long preamble before the call: the budget keeps the short
        // tool_result turn but cannot afford the assistant turn it answers.
        $withTool = MessageEntity::assistantMessage(
            $conversation,
            new PartCollection([
                new TextPart(str_repeat('Let me check the clock carefully. ', 40)),
                new ToolPart('call_1', 'clock', [], 'result', '12:00'),
            ]),
            $question,
            new CreditCount(0),
            $model
        );
        $followUp = MessageEntity::userMessage($conversation, new Content('And now?'), $user, $model, new CreditCount(0), $withTool);

        $messages = (new AnthropicHistory(
            $this->createMock(FileService::class),
            new Gpt3Tokenizer(new Gpt3TokenizerConfig()),
        ))->buildMessages($followUp, maxContextTokens: 60);
        $encoded = json_encode($messages, JSON_THROW_ON_ERROR);

        self::assertSame('user', $messages[0]['role']);
        self::assertStringNotContainsString('tool_result', $encoded, 'a result without its call is rejected by the API');
        self::assertStringContainsString('And now?', $encoded);
    }

    private function image(string $name): ImageFileEntity
    {
        return new ImageFileEntity(
            new Storage('external'),
            new ObjectKey('images/' . $name),
            new Url('https://example.test/' . $name),
            new Size(1024),
            new Width(64),
            new Height(64),
            new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj')
        );
    }
}
