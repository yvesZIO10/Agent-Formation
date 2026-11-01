<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\Custom\MessageService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class CustomMessageHistoryTest extends TestCase
{
    public function testToolMessagesDoNotBreakConversationRoleAlternation(): void
    {
        $service = (new ReflectionClass(MessageService::class))
            ->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(
            MessageService::class,
            'appendAlternatingMessages'
        );

        $messages = $method->invoke($service, [], [
            ['role' => 'user', 'content' => 'First question'],
            ['role' => 'tool', 'content' => 'First tool result'],
            ['role' => 'user', 'content' => 'Follow-up question'],
            ['role' => 'tool', 'content' => 'Second tool result'],
        ]);

        self::assertSame([
            ['role' => 'user', 'content' => 'First question'],
            ['role' => 'tool', 'content' => 'First tool result'],
            ['role' => 'assistant', 'content' => 'Please continue.'],
            ['role' => 'user', 'content' => 'Follow-up question'],
            ['role' => 'tool', 'content' => 'Second tool result'],
            ['role' => 'user', 'content' => 'Please continue.'],
        ], $messages);
    }

    public function testTextWrittenAfterAToolResultIsReplayedAfterIt(): void
    {
        // Vu avec call_agent (22/09) : la réponse écrite après le résultat de
        // l'outil était rejouée avant lui, dans le même message que l'appel.
        [$user, $workspace] = \Tests\Support\Fixtures::userAndWorkspace();
        $conversation = \Tests\Support\Fixtures::conversation($workspace, $user);
        $question = \Tests\Support\Fixtures::userMessage($conversation, $user, 'Fais le rapport.');
        $answer = \Ai\Domain\Entities\MessageEntity::assistantMessage($conversation, new \Ai\Domain\ValueObjects\Parts\PartCollection([
            new \Ai\Domain\ValueObjects\Parts\TextPart('Je confie ce travail.'),
            new \Ai\Domain\ValueObjects\Parts\ToolPart('call_1', 'call_agent', ['task' => 'Rapport'], 'result', '{"status":"started"}'),
            new \Ai\Domain\ValueObjects\Parts\TextPart('L’Agent Rapports s’en charge.'),
        ]), $question, new \Billing\Domain\ValueObjects\CreditCount(0), new \Ai\Domain\ValueObjects\Model('test-chat-model'));

        $service = (new ReflectionClass(MessageService::class))->newInstanceWithoutConstructor();
        $turn = (new ReflectionMethod(MessageService::class, 'toolTurn'))->invoke($service, $answer);

        self::assertSame([
            ['assistant', 'Je confie ce travail.', 'call_1'],
            ['tool', '{"status":"started"}', 'call_1'],
            ['assistant', 'L’Agent Rapports s’en charge.', null],
        ], array_map(fn ($m) => [$m['role'], $m['content'], $m['tool_calls'][0]['id'] ?? $m['tool_call_id'] ?? null], $turn));
    }
}
