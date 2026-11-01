<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\EditorBlockAuthors;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

final class EditorBlockAuthorsTest extends TestCase
{
    private function blocks(array $texts): array
    {
        $blocks = [];
        foreach ($texts as $id => $text) {
            $blocks[] = ['id' => $id, 'type' => 'paragraph', 'data' => ['text' => $text]];
        }

        return $blocks;
    }

    public function testTheWriterOfAChangedBlockIsKeptAndOthersStay(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = Fixtures::document($workspace, $user, 'Plan');
        $authors = new EditorBlockAuthors();

        $document->setEditorValue(['blocks' => $this->blocks(['a' => 'One', 'b' => 'Two'])]);
        $authors->record($document, [], $user);
        $first = $document->getMeta(EditorBlockAuthors::META_KEY);
        self::assertSame(['a', 'b'], array_keys($first));
        self::assertSame('user', $first['a']['kind']);

        // The assistant rewrites "b" and adds "c"; "a" keeps its writer.
        $before = $document->getEditorValue()['blocks'];
        $document->setEditorValue(['blocks' => $this->blocks(['a' => 'One', 'b' => 'Two, better', 'c' => 'Three'])]);
        $authors->record($document, $before, $user, byAgent: true);
        $second = $document->getMeta(EditorBlockAuthors::META_KEY);

        self::assertSame($first['a'], $second['a']);
        self::assertSame('agent', $second['b']['kind']);
        self::assertNull($second['b']['name']);
        self::assertSame('agent', $second['c']['kind']);

        // The same text in other markup is not a change; a deleted block is forgotten.
        $before = $document->getEditorValue()['blocks'];
        $document->setEditorValue(['blocks' => [
            ['id' => 'a', 'type' => 'paragraph', 'data' => ['text' => 'One']],
            ['id' => 'b', 'type' => 'paragraph', 'data' => ['text' => 'Two, better']],
        ]]);
        $authors->record($document, $before, $user);
        $third = $document->getMeta(EditorBlockAuthors::META_KEY);

        self::assertSame(['a', 'b'], array_keys($third));
        self::assertSame('agent', $third['b']['kind']);
    }

    public function testARoutineWritesUnderItsOwnNameForWhoSignedIt(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = Fixtures::document($workspace, $user, 'Suivi');
        $document->setEditorValue(['blocks' => $this->blocks(['a' => 'Brief'])]);
        $before = $document->getEditorValue()['blocks'];
        $document->setEditorValue(['blocks' => $this->blocks(['a' => 'Brief', 'b' => 'Point du 01/10'])]);

        (new EditorBlockAuthors())->record($document, $before, $user, byAgent: true, routine: 'Veille Dunia');
        $author = $document->getMeta(EditorBlockAuthors::META_KEY)['b'];

        self::assertSame(['routine', 'Veille Dunia', (string) $user->getId()], [$author['kind'], $author['name'], $author['user_id']]);
        self::assertSame('0a1b2c3d-0000-7000-8000-000000000001', \AgentWork\Application\MissionTools::pageOf(['payload' => ['document_id' => '0a1b2c3d-0000-7000-8000-000000000001']]));
        self::assertNull(\AgentWork\Application\MissionTools::pageOf(['payload' => ['document_id' => "x' OR 1"]]));
    }

    public function testBlocksWithoutIdsYetAreRecognisedByTheirText(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = Fixtures::document($workspace, $user, 'Plan');
        $before = [
            ['type' => 'paragraph', 'data' => ['text' => 'Kept']],
            ['type' => 'paragraph', 'data' => ['text' => 'Old']],
        ];
        $document->setEditorValue(['blocks' => $this->blocks(['x' => 'Kept', 'y' => 'New'])]);

        (new EditorBlockAuthors())->record($document, $before, $user, byAgent: true);

        self::assertSame(['y'], array_keys($document->getMeta(EditorBlockAuthors::META_KEY)));
    }

    public function testAPersonEditingTheAssistantsBlockTakesItOver(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = Fixtures::document($workspace, $user, 'Plan');
        $authors = new EditorBlockAuthors();

        $document->setEditorValue(['blocks' => $this->blocks(['a' => 'Draft'])]);
        $authors->record($document, [], $user, byAgent: true);
        $before = $document->getEditorValue()['blocks'];
        $document->setEditorValue(['blocks' => $this->blocks(['a' => 'Draft, reworked'])]);
        $authors->record($document, $before, $user);

        self::assertSame('user', $document->getMeta(EditorBlockAuthors::META_KEY)['a']['kind']);
    }
}
