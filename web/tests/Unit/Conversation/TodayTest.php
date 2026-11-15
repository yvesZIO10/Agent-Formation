<?php

declare(strict_types=1);

namespace Tests\Unit\Conversation;

use Conversation\Application\ConversationTurns;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/** Claude is told the day (test du palier 4 : « avant le 20/11 » became 2025). */
final class TodayTest extends TestCase
{
    public function testTheDayAndTheRuleForADateWithoutItsYear(): void
    {
        $line = ConversationTurns::today(new DateTimeImmutable('2026-11-15 11:40:00'));

        self::assertStringContainsString('Nous sommes le 15/11/2026 (2026-11-15).', $line);
        self::assertStringContainsString('jamais une date passée', $line);
    }
}
