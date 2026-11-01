<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Infrastructure\Services\Anthropic\MessageHistoryBuilder as AnthropicHistory;
use Ai\Infrastructure\Services\OpenAi\MessageHistoryBuilder as OpenAiHistory;
use Billing\Domain\ValueObjects\CreditCount;
use File\Infrastructure\FileService;
use Gioni06\Gpt3Tokenizer\Gpt3Tokenizer;
use Gioni06\Gpt3Tokenizer\Gpt3TokenizerConfig;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

/**
 * A tool call persisted without its result (the generation died between the
 * call and the tool's answer) must never be replayed to the provider: both
 * APIs reject a call with no output, which would fail every later turn of
 * the conversation branch.
 */
final class OrphanToolCallHistoryTest extends TestCase
{
    public function testOpenAiHistorySkipsACallThatNeverGotItsResult(): void
    {
        $followUp = $this->followUpAfterOrphanCall();

        $input = (new OpenAiHistory($this->createMock(FileService::class)))->buildInput($followUp);
        $types = array_column($input, 'type');

        self::assertNotContains('function_call', $types);
        self::assertNotContains('function_call_output', $types);
        self::assertStringContainsString('And now?', json_encode($input, JSON_THROW_ON_ERROR));
    }

    public function testAnthropicHistorySkipsACallThatNeverGotItsResult(): void
    {
        $followUp = $this->followUpAfterOrphanCall();

        $messages = (new AnthropicHistory(
            $this->createMock(FileService::class),
            new Gpt3Tokenizer(new Gpt3TokenizerConfig()),
        ))->buildMessages($followUp);
        $encoded = json_encode($messages, JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString('tool_use', $encoded);
        self::assertStringNotContainsString('tool_result', $encoded);
        self::assertStringContainsString('And now?', $encoded);
    }

    public function testAnthropicHistoryKeepsTheTextWrittenAfterAToolResultAfterIt(): void
    {
        // Vu avec call_agent (22/09) : la réponse écrite après le résultat de
        // l'outil était rejouée avant lui.
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $model = new Model('test-chat-model');
        $question = Fixtures::userMessage($conversation, $user, 'Fais le rapport.');
        $answer = MessageEntity::assistantMessage($conversation, new PartCollection([
            new \Ai\Domain\ValueObjects\Parts\TextPart('Je confie ce travail.'),
            new ToolPart('call_1', 'call_agent', ['task' => 'Rapport'], 'result', '{"status":"started"}'),
            new \Ai\Domain\ValueObjects\Parts\TextPart('L’Agent Rapports s’en charge.'),
        ]), $question, new CreditCount(0), $model);
        $followUp = MessageEntity::userMessage($conversation, new Content('Où en est-il ?'), $user, $model, new CreditCount(0), $answer);

        $messages = (new AnthropicHistory($this->createMock(FileService::class), new Gpt3Tokenizer(new Gpt3TokenizerConfig())))->buildMessages($followUp);
        $shape = array_map(fn ($m) => $m['role'] . ':' . implode(',', array_column($m['content'], 'type')), $messages);

        self::assertSame(['user:text', 'assistant:text,tool_use', 'user:tool_result', 'assistant:text', 'user:text'], $shape);
    }

    private function followUpAfterOrphanCall(): MessageEntity
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $model = new Model('test-chat-model');

        $question = Fixtures::userMessage($conversation, $user, 'What time is it?');

        $interrupted = MessageEntity::assistantMessage(
            $conversation,
            new PartCollection([new ToolPart('call_1', 'clock', ['tz' => 'UTC'], 'call', null)]),
            $question,
            new CreditCount(0),
            $model
        );

        return MessageEntity::userMessage(
            $conversation,
            new Content('And now?'),
            $user,
            $model,
            new CreditCount(0),
            $interrupted
        );
    }
}
