<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Presentation\Services\DocumentPresentationBlocks;
use Presentation\Services\EditorAssetAccess;

/** A document's blocks as a client presentation shows them (e25). */
final class DocumentPresentationBlocksTest extends TestCase
{
    public function testTheClientGetsTheTextAndMediaNotTheTeamsOwnBlocks(): void
    {
        $blocks = DocumentPresentationBlocks::from([
            ['id' => 'a', 'type' => 'header', 'data' => ['text' => 'Brief Dunia', 'level' => 1]],
            ['id' => 'b', 'type' => 'paragraph', 'data' => ['text' => 'Voir <a href="/app/editor/x">la note</a> et <a href="https://dunia.ci">le site</a>.']],
            ['id' => 'c', 'type' => 'paragraph', 'data' => ['text' => '', 'hint' => 'Le public visé']],
            ['id' => 'd', 'type' => 'instructions', 'data' => ['text' => 'Tutoie le lecteur.']],
            ['id' => 'e', 'type' => 'action', 'data' => ['text' => 'Rédige trois accroches.']],
            ['id' => 'f', 'type' => 'avataworkAsset', 'data' => ['asset_id' => 'library:i1', 'asset_type' => 'image', 'title' => 'Bouteille']],
            ['id' => 'g', 'type' => 'avataworkAsset', 'data' => ['asset_id' => EditorAssetAccess::RESTRICTED]],
            ['id' => 'h', 'type' => 'avataworkAsset', 'data' => ['asset_id' => 'library:d1', 'asset_type' => 'document', 'title' => 'Note interne']],
            ['id' => 'i', 'type' => 'checklist', 'data' => ['items' => [['text' => 'Tourner', 'checked' => true], ['text' => '', 'checked' => false]]]],
            ['id' => 'j', 'type' => 'table', 'data' => ['content' => [['Poste', 'Budget'], ['Musique', '2 000 €']]]],
            ['id' => 'k', 'type' => 'delimiter', 'data' => []],
        ]);

        self::assertSame(['header', 'paragraph', 'avataworkAsset', 'list', 'list'], array_column($blocks, 'type'));
        self::assertSame('Voir la note et <a href="https://dunia.ci">le site</a>.', $blocks[1]['data']['text']);
        self::assertSame('Bouteille', $blocks[2]['data']['title']);
        self::assertSame(['Tourner'], array_column($blocks[3]['data']['items'], 'content'));
        self::assertSame(['Poste — Budget', 'Musique — 2 000 €'], array_column($blocks[4]['data']['items'], 'content'));
        // Own ids: the same page can be added twice.
        self::assertNotContains('a', array_column($blocks, 'id'));
    }
}
