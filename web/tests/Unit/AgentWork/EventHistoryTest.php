<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Infrastructure\Anthropic\EventHistory;
use PHPUnit\Framework\TestCase;

final class EventHistoryTest extends TestCase
{
    public function testAFrameTheAgentLookedAtIsNotKeptInItsHistory(): void
    {
        $event = ['id' => 'e1', 'type' => 'agent.tool_result', 'content' => [
            ['type' => 'text', 'text' => 'recheck_11.png'],
            ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => str_repeat('A', 1000)]],
        ]];

        $kept = EventHistory::withoutInlineData($event);

        self::assertSame('recheck_11.png', $kept['content'][0]['text']);
        self::assertSame(['type' => 'base64', 'media_type' => 'image/png', 'data' => '', 'omitted' => true], $kept['content'][1]['source']);
    }
}
