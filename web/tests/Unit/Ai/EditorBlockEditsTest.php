<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\EditorBlockEdits;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class EditorBlockEditsTest extends TestCase
{
    private const BLOCKS = [
        ['id' => 'title', 'type' => 'header', 'data' => ['text' => 'Plan', 'level' => 1]],
        ['id' => 'intro', 'type' => 'paragraph', 'data' => ['text' => 'Old intro.']],
        ['id' => 'end', 'type' => 'paragraph', 'data' => ['text' => 'Closing.']],
    ];

    public function testReplacingABlockKeepsItsIdAndTouchesNothingElse(): void
    {
        $result = (new EditorBlockEdits())->apply(self::BLOCKS, [
            ['action' => 'replace', 'block_id' => 'intro', 'markdown' => 'A **new** intro.'],
        ]);

        self::assertSame(['title', 'intro', 'end'], array_column($result['blocks'], 'id'));
        self::assertSame('paragraph', $result['blocks'][1]['type']);
        self::assertStringContainsString('new', $result['blocks'][1]['data']['text']);
        self::assertSame(self::BLOCKS[0], $result['blocks'][0]);
        self::assertSame(self::BLOCKS[2], $result['blocks'][2]);
        self::assertSame(['intro'], $result['changed']);
    }

    public function testPlacesAMediaItMayShowAfterItsTextAndRefusesOneItMayNot(): void
    {
        $media = fn (string $id): ?array => $id === 'img-1'
            ? ['asset_id' => 'library:img-1', 'library_item_id' => 'img-1', 'asset_type' => 'image', 'title' => 'Bissap']
            : null;

        $result = (new EditorBlockEdits())->apply(self::BLOCKS, [
            ['action' => 'insert_after', 'block_id' => 'intro', 'media' => 'img-1'],
            ['action' => 'insert_after', 'block_id' => 'end', 'markdown' => 'Le visuel :', 'media' => 'img-1'],
        ], $media);

        self::assertSame(['header', 'paragraph', 'avataworkAsset', 'paragraph', 'paragraph', 'avataworkAsset'], array_column($result['blocks'], 'type'));
        self::assertSame('img-1', $result['blocks'][2]['data']['library_item_id']);
        self::assertCount(3, $result['changed']);

        $this->expectException(InvalidArgumentException::class);
        (new EditorBlockEdits())->apply(self::BLOCKS, [['action' => 'insert_after', 'block_id' => 'end', 'media' => 'not-mine']], $media);
    }

    public function testThePagesActionsAndInstructionsAreWrittenAfterNeverOver(): void
    {
        $blocks = [...self::BLOCKS, ['id' => 'act', 'type' => 'action', 'data' => ['text' => 'Résume']]];

        $result = (new EditorBlockEdits())->apply($blocks, [['action' => 'insert_after', 'block_id' => 'act', 'markdown' => '- Un']]);
        self::assertSame(['title', 'intro', 'end', 'act', $result['changed'][0]], array_column($result['blocks'], 'id'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('insert_after');
        (new EditorBlockEdits())->apply($blocks, [['action' => 'replace', 'block_id' => 'act', 'markdown' => '- Un']]);
    }

    public function testInsertsDeletesAndAddressesTheDocumentAsItWasRead(): void
    {
        $result = (new EditorBlockEdits())->apply(self::BLOCKS, [
            ['action' => 'delete', 'block_id' => 'title'],
            // Still addressed by its id after the delete above moved it.
            ['action' => 'insert_after', 'block_id' => 'intro', 'markdown' => "## Steps\n\n- One\n- Two"],
            ['action' => 'insert_after', 'block_id' => 'end', 'markdown' => 'Signed.'],
        ]);

        self::assertSame(
            ['paragraph', 'header', 'list', 'paragraph', 'paragraph'],
            array_column($result['blocks'], 'type')
        );
        self::assertSame(['title'], $result['removed']);
        self::assertCount(3, $result['changed']);
        self::assertSame($result['changed'][0], $result['blocks'][1]['id']);
    }

    public function testBlocksWithoutIdsAreAddressedByPositionAndLeaveWithIds(): void
    {
        $blocks = array_map(static function (array $block): array {
            unset($block['id']);
            return $block;
        }, self::BLOCKS);

        $result = (new EditorBlockEdits())->apply($blocks, [
            ['action' => 'replace', 'block_id' => 'pos-1', 'markdown' => 'Rewritten.'],
            ['action' => 'insert_before', 'block_id' => 'start', 'markdown' => 'First.'],
        ]);

        self::assertSame('First.', $result['blocks'][0]['data']['text']);
        self::assertSame('Rewritten.', $result['blocks'][2]['data']['text']);
        foreach ($result['blocks'] as $block) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{10}$/', $block['id']);
        }
        self::assertContains($result['blocks'][2]['id'], $result['changed']);
    }

    public function testAnUnknownBlockTellsTheAssistantToReadAgain(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/no block "gone".*Read the document again/');

        (new EditorBlockEdits())->apply(self::BLOCKS, [
            ['action' => 'replace', 'block_id' => 'gone', 'markdown' => 'x'],
        ]);
    }

    public function testAnEmptyReplacementIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/use "delete"/');

        (new EditorBlockEdits())->apply(self::BLOCKS, [
            ['action' => 'replace', 'block_id' => 'intro', 'markdown' => '  '],
        ]);
    }
}
