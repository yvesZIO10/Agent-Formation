<?php

declare(strict_types=1);

namespace Tests\Unit\Conversation;

use Conversation\Application\ConversationContext;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/** The agent is told the hour of the creator, not the one of the server (« avant le 20/11 » once became a year ago). */
final class ConversationContextTest extends TestCase
{
    public function testTheHourIsTheOneOfTheCreator(): void
    {
        $now = new DateTimeImmutable('2026-12-31 23:42:10', new DateTimeZone('UTC'));

        self::assertStringStartsWith('Il est 00:42, le vendredi 1er janvier 2027 (2027-01-01, à l\'heure du créateur, fuseau Europe/Paris).', ConversationContext::hour($now, 'Europe/Paris'));
        self::assertStringStartsWith('Il est 23:42, le jeudi 31 décembre 2026 (2026-12-31, heure UTC : le fuseau du créateur n\'est pas connu).', ConversationContext::hour($now, null));
    }

    public function testADateSaidWithoutItsYearIsTheNextOne(): void
    {
        self::assertStringContainsString('Une date dite sans année est la prochaine à venir.', ConversationContext::hour(new DateTimeImmutable(), 'Africa/Abidjan'));
    }
}
