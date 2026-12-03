<?php

declare(strict_types=1);

namespace Tests\Conversation;

use Conversation\Application\StyleLibrary;
use Conversation\Application\Tools\SearchStyleReferencesTool;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Infrastructure\ConversationModuleBootstrapper;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;

final class StyleLibraryAndToolTest extends TestCase
{
    public function testLibraryLoadsAllCuratedStyleDnaEntries(): void
    {
        $root = dirname(__DIR__, 2);
        $lib = new StyleLibrary($root);

        $all = $lib->all();
        self::assertGreaterThanOrEqual(12, count($all));
        self::assertGreaterThanOrEqual(6, count($lib->categories()));

        foreach ($all as $style) {
            self::assertNotEmpty($style['id'] ?? null);
            self::assertNotEmpty($style['name'] ?? null);
            self::assertNotEmpty($style['swatch'] ?? null);
            self::assertIsArray($style['style_dna'] ?? null);
            self::assertNotEmpty($style['style_dna']['camera_and_continuity'] ?? null);
            self::assertNotEmpty($style['style_dna']['anti_cliches'] ?? null);
            self::assertNotEmpty($style['style_dna']['injection_rule'] ?? null);
        }
    }

    public function testSearchRanksRelevantStylesAndLookupReturnsFullDna(): void
    {
        $root = dirname(__DIR__, 2);
        $lib = new StyleLibrary($root);
        $tool = new SearchStyleReferencesTool($lib);

        // The library of video directions served the server 2D engine: it left the agent with it (03/12/2026).
        self::assertNotContains(SearchStyleReferencesTool::class, ConversationModuleBootstrapper::TOOLS);

        $conv = $this->createStub(ConversationEntity::class);
        $user = $this->createStub(UserEntity::class);

        $searchRes = $tool->call($conv, $user, ['query' => 'lancement SaaS interface morphing', 'limit' => 3]);
        self::assertSame(3, $searchRes['count']);
        self::assertSame('morph-ui-states', $searchRes['styles'][0]['id']);

        $mobileRes = $tool->call($conv, $user, ['query' => 'application mobile scan terrain', 'limit' => 2]);
        self::assertSame('mobile-handheld-demo', $mobileRes['styles'][0]['id']);

        $detail = $tool->call($conv, $user, ['style_id' => 'editorial-paper-ink']);
        self::assertTrue($detail['found']);
        self::assertSame('Éditorial papier & encre', $detail['style']['name']);
        self::assertArrayHasKey('style_dna', $detail['style']);
        self::assertArrayHasKey('reminder', $detail);

        $missing = $tool->call($conv, $user, ['style_id' => 'does-not-exist']);
        self::assertFalse($missing['found']);
        self::assertNotEmpty($missing['available_ids']);
    }
}
