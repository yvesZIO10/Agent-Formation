<?php

declare(strict_types=1);

namespace Tests\Unit\Conversation;

use Conversation\Application\ConversationTurns;
use PHPUnit\Framework\TestCase;

/** Words said at the voice while a card of Claude waited: its result goes back right after the call. */
final class HistoryOrderTest extends TestCase
{
    public function testWordsSaidWhileACardWaitsDoNotSeparateTheCallFromItsResult(): void
    {
        $call = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'validate_scenario', 'input' => ['version' => 1]];
        $result = ['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => '{}'];
        $said = ['type' => 'text', 'text' => 'Mais je ne sais pas si c’est tout'];

        // As the thread of 22/11 had it: the words, merged before the result.
        self::assertSame(
            [
                ['role' => 'assistant', 'content' => [$call]],
                ['role' => 'user', 'content' => [$result, $said]],
            ],
            ConversationTurns::answeredRightAfter([
                ['role' => 'assistant', 'content' => [$call]],
                ['role' => 'user', 'content' => [$said, $result]],
            ]),
        );
    }

    public function testGptSpeakingBeforeTheClickDoesNotSeparateThemEither(): void
    {
        $call = ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'validate_scenario', 'input' => []];
        $result = ['type' => 'tool_result', 'tool_use_id' => 'toolu_2', 'content' => '{}'];
        $user = ['type' => 'text', 'text' => 'Je valide'];
        $gpt = ['type' => 'text', 'text' => 'Clique sur Confirmer.'];

        self::assertSame(
            [
                ['role' => 'assistant', 'content' => [$call]],
                ['role' => 'user', 'content' => [$result, $user]],
                ['role' => 'assistant', 'content' => [$gpt]],
            ],
            ConversationTurns::answeredRightAfter([
                ['role' => 'assistant', 'content' => [$call]],
                ['role' => 'user', 'content' => [$user]],
                ['role' => 'assistant', 'content' => [$gpt]],
                ['role' => 'user', 'content' => [$result]],
            ]),
        );
    }

    public function testAValidHistoryIsLeftAsItIs(): void
    {
        $history = [
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Bonjour']]],
            ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 't', 'name' => 'x', 'input' => []]]],
            ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 't', 'content' => '{}']]],
            ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Voilà']]],
        ];

        self::assertSame($history, ConversationTurns::answeredRightAfter($history));
    }

    public function testBackgroundNoteDuringActiveSignedThinkingToolTurnDoesNotMutateAssistantMessage(): void
    {
        $thinking = ['type' => 'thinking', 'thinking' => 'Inspecting recorded video...', 'signature' => 'sig_abc123'];
        $call = ['type' => 'tool_use', 'id' => 'toolu_mem', 'name' => 'memory', 'input' => ['command' => 'insert']];
        $note = ['type' => 'text', 'text' => 'La vidéo est prête : vous pouvez la regarder ici.'];
        $result = ['type' => 'tool_result', 'tool_use_id' => 'toolu_mem', 'content' => 'ok'];

        $merged = ConversationTurns::mergeRoleEntries([
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Lance le tuto']]],
            ['role' => 'assistant', 'content' => [$thinking, $call]],
            // What the platform says mid-turn, right between the call and its result: never in the agent's mouth.
            ['role' => 'user', 'content' => ConversationTurns::marked('notification_demobox', [$note])],
            ['role' => 'user', 'content' => [$result]],
        ]);
        $final = ConversationTurns::answeredRightAfter($merged);

        self::assertSame(
            [
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Lance le tuto']]],
                ['role' => 'assistant', 'content' => [$thinking, $call]],
                [
                    'role' => 'user',
                    'content' => [
                        $result,
                        ['type' => 'text', 'text' => "<notification_demobox>\nLa vidéo est prête : vous pouvez la regarder ici.\n</notification_demobox>"],
                    ],
                ],
            ],
            $final,
        );
    }
}
