<?php

declare(strict_types=1);

namespace Tests\Conversation;

use Conversation\Application\Tools\MemoryTool;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MemoryToolTest extends TestCase
{
    public function testNormalizesValidMemoryPaths(): void
    {
        self::assertSame('', MemoryTool::normalizePath('/memories', true));
        self::assertSame('', MemoryTool::normalizePath('/memories/', true));
        self::assertSame('charte.md', MemoryTool::normalizePath('/memories/charte.md', false));
        self::assertSame('equipes/logistique.md', MemoryTool::normalizePath('/memories/equipes/logistique.md', false));
        self::assertSame('savoir-faire/compte-rendu-de-réunion.md', MemoryTool::normalizePath('/memories/savoir-faire/compte-rendu-de-réunion.md', false));
    }

    public function testRejectsTraversalAndOutsidePaths(): void
    {
        foreach (['/etc/passwd', '/memories/../secret.txt', '/memories/a/../b.md', 'charte.md', '/memories/'] as $bad) {
            try {
                MemoryTool::normalizePath($bad, false);
                self::fail("Expected rejection for path: {$bad}");
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
    }
}
