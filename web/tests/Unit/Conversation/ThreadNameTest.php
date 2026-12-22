<?php

declare(strict_types=1);

namespace Tests\Unit\Conversation;

use Conversation\Domain\Entities\ConversationEntity;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** A thread named after the first words of its creator is never cut in the middle of a word. */
final class ThreadNameTest extends TestCase
{
    public function testTheNameStopsAtAWholeWord(): void
    {
        $long = 'Prépare une formation complète sur la facturation électronique pour nos nouveaux collaborateurs du siège';
        $name = $this->named($long);
        self::assertSame('Prépare une formation complète sur la facturation électronique pour nos nouveaux…', $name);
        self::assertSame('Un titre court', $this->named("  Un titre\n court "));
        self::assertSame(81, mb_strlen($this->named(str_repeat('a', 200))), 'a single endless word is cut where it must be');
    }

    private function named(string $text): string
    {
        $class = new ReflectionClass(ConversationEntity::class);
        $thread = $class->newInstanceWithoutConstructor();
        $class->getProperty('title')->setValue($thread, '');
        $thread->nameAfter($text);
        return $thread->getTitle();
    }
}
