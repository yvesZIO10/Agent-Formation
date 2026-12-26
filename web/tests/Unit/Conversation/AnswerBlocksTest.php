<?php

declare(strict_types=1);

namespace Tests\Unit\Conversation;

use Conversation\Application\ConversationTurns;
use Conversation\Domain\Entities\ConversationMessageEntity;
use Conversation\Infrastructure\ClaudeStreamReader;
use PHPUnit\Framework\TestCase;

/** What is kept of an answer that was cut, or that another model took over: only what may be sent back, or run. */
final class AnswerBlocksTest extends TestCase
{
    private const THINKING = ['type' => 'thinking', 'thinking' => 'Voyons.', 'signature' => 's'];
    private const TEXT = ['type' => 'text', 'text' => 'Voici.'];
    private const CALL = ['type' => 'tool_use', 'id' => 't1', 'name' => 'write_document', 'input' => []];
    private const SEARCH = ['type' => 'server_tool_use', 'id' => 's1', 'name' => 'web_search', 'input' => []];
    private const FOUND = ['type' => 'web_search_tool_result', 'tool_use_id' => 's1', 'content' => []];
    private const HANDED = ['type' => 'fallback', 'from' => ['model' => 'a'], 'to' => ['model' => 'b']];

    public function testAWholeAnswerIsKeptWhole(): void
    {
        $blocks = [self::THINKING, self::TEXT, self::SEARCH, self::CALL];

        self::assertSame($blocks, ConversationTurns::usable($blocks, false));
    }

    public function testTheBlockThatWasCutGoesWithTheSearchThatNeverEnded(): void
    {
        self::assertSame([self::THINKING, self::TEXT], ConversationTurns::usable([self::THINKING, self::TEXT, self::CALL], true));
        self::assertSame([self::TEXT, self::SEARCH, self::FOUND, self::TEXT], ConversationTurns::usable([self::TEXT, self::SEARCH, self::FOUND, self::TEXT], true));
        self::assertSame([self::TEXT], ConversationTurns::usable([self::SEARCH, self::TEXT], true));
    }

    public function testWhatTheFirstModelWantedToDoIsNotDoneOnceItGaveUp(): void
    {
        $second = ['id' => 't2'] + self::CALL;

        self::assertSame(
            [self::TEXT, self::SEARCH, self::FOUND, self::HANDED, self::THINKING, $second],
            ConversationTurns::usable([self::THINKING, self::TEXT, self::SEARCH, self::FOUND, self::CALL, self::HANDED, self::THINKING, $second], false),
        );
    }

    /** Two sentences with an action between them are two paragraphs, live and once read back; one cut by its sources is one. */
    public function testTheWordsAroundAnActionAreNotGluedTogether(): void
    {
        $live = '';
        $reader = new ClaudeStreamReader(static function (string $text) use (&$live): void {
            $live .= $text;
        });
        $frames = [];
        foreach (['Je lis le fichier.', self::SEARCH, self::FOUND, 'Les ventes montent', ' de 12 %', ' en août.'] as $i => $block) {
            $frames[] = ['type' => 'content_block_start', 'index' => $i, 'content_block' => is_string($block) ? ['type' => 'text', 'text' => ''] : $block];
            if (is_string($block)) {
                $frames[] = ['type' => 'content_block_delta', 'index' => $i, 'delta' => ['type' => 'text_delta', 'text' => $block]];
            }
        }
        $frames[] = ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn']];
        $reader->read(array_map(static fn(array $f): string => 'data: ' . json_encode($f) . "\n\n", $frames));

        self::assertSame("Je lis le fichier.\n\nLes ventes montent de 12 % en août.", $live);
        self::assertSame($live, ConversationMessageEntity::words($reader->blocks()));
        self::assertSame('Je lis le fichier.', $reader->blocks()[0]['text'], 'the model gets its own words back, unchanged');
        $reader->stop();
        self::assertSame($live, ConversationMessageEntity::words($reader->blocks()), 'stopped there too');
    }
}
