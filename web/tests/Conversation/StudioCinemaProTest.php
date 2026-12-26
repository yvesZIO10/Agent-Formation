<?php

declare(strict_types=1);

namespace Tests\Conversation;

use Conversation\Application\Tools\FetchStockMediaTool;
use Conversation\Application\Tools\MakeFilmTool;
use Conversation\Infrastructure\ConversationModuleBootstrapper;
use PHPUnit\Framework\TestCase;

final class StudioCinemaProTest extends TestCase
{
    public function testAFilmAndItsRealMediaAreGivenToTheAgent(): void
    {
        self::assertContains(FetchStockMediaTool::class, ConversationModuleBootstrapper::TOOLS);
        self::assertContains(MakeFilmTool::class, ConversationModuleBootstrapper::TOOLS);
    }
}
