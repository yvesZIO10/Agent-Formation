<?php

declare(strict_types=1);

namespace Tests\Unit\Learning;

use Learning\Application\WebinarSources;
use PHPUnit\Framework\TestCase;

final class WebinarSourcesTest extends TestCase
{
    public function testScopeRequiresSelectedDocumentsOrFolder(): void
    {
        self::assertSame(['kind' => 'documents', 'item_ids' => []], WebinarSources::filters(['kb_item_ids_json' => null]));
        $folder = str_repeat('a', 16);
        self::assertSame(['kind' => 'documents', 'folder_id' => \Ramsey\Uuid\Uuid::fromBytes($folder)->toString()],
            WebinarSources::filters(['kb_item_ids_json' => null, 'kb_folder_id' => $folder]));
        foreach (['[]', 'bad', '[null]'] as $raw) {
            self::assertSame([], WebinarSources::filters(['kb_item_ids_json' => $raw, 'kb_folder_id' => str_repeat('a', 16)])['item_ids']);
        }
    }

    public function testRankDensePageAndKeepExceptionIndependentOfTheScript(): void
    {
        $pages = [];
        foreach (range(1, 10) as $n) {
            $pages[] = ['page' => $n, 'speaker_script' => 'Il faut tout ranger.', 'extracted_text' => str_repeat('Détail. ', 385) . ($n === 8 ? 'Quarantaine si étiquette absente.' : 'Déposer au quai.')];
        }
        $hits = WebinarSources::deck(['webinar_config_json' => ['deck_pages' => $pages]], 'Que faire si étiquette absente ?');
        $voice = WebinarSources::spokenDeck(['webinar_config_json' => ['deck_pages' => $pages]]);
        self::assertStringContainsString('Page 8 — Détail.', $voice);
        self::assertStringNotContainsString('tout ranger', $voice);
        self::assertLessThan(6500, mb_strlen($voice));
        self::assertSame(8, $hits[0]['page']);
        self::assertStringContainsString('Quarantaine', $hits[0]['excerpt']);
        self::assertStringNotContainsString('tout ranger', $hits[0]['excerpt']);
    }

    public function testKeepActualPageAndCheckTheQuotedWordsBeforeSpeaking(): void
    {
        $src = [WebinarSources::knowledge(['title' => 'Entrepôt', 'excerpt' => "Porter au\nposte B.", 'page' => 7], 'poste')];
        $answer = ['answer' => 'Déposez au poste B.', 'quote' => 'Porter au poste B'];
        self::assertSame('Page 7. Déposez au poste B.', WebinarSources::citedAnswer(json_encode($answer), $src, 'fr'));
        foreach ([['quote' => 'poste A'], ['answer' => 'Page 3, au quai.'], ['quote' => '']] as $bad) {
            self::assertNull(WebinarSources::citedAnswer(json_encode($bad + $answer), $src, 'fr'));
        }
        self::assertNull(WebinarSources::citedAnswer('{}', $src, 'fr'));
        $again = ['page' => 8] + $src[0];
        self::assertNull(WebinarSources::citedAnswer(json_encode($answer), [$src[0], $again], 'fr'));
        self::assertSame('Page 7. Déposez au poste B.', WebinarSources::citedAnswer(json_encode($answer), [$src[0], $src[0]], 'fr'));
        $notes = WebinarSources::deck(['webinar_config_json' => ['deck_pages' => [['page' => 3, 'speaker_script' => 'Porter au poste B']]]], 'poste');
        self::assertSame('Déposez au poste B.', WebinarSources::citedAnswer(json_encode($answer), $notes, 'fr'));
    }

    public function testFallbackToIndexedDeckChunksWhenDeckPagesAreEmpty(): void
    {
        $chunks = [
            ['page' => 1, 'position' => 0, 'label' => 'Tarifs', 'body' => 'Plan Solaris-42 : 350 euros par mois.'],
            ['page' => 2, 'position' => 1, 'label' => 'Support', 'body' => 'Responsable support : Sophie Laurent, delai 15 minutes.'],
        ];

        $voice = WebinarSources::spokenDeck(['webinar_config_json' => null], $chunks);
        self::assertStringContainsString('Page 1 — Plan Solaris-42 : 350 euros par mois.', $voice);
        self::assertStringContainsString('Page 2 — Responsable support : Sophie Laurent, delai 15 minutes.', $voice);

        $hits = WebinarSources::deckChunks($chunks, 'Qui est responsable du support ?');
        self::assertNotEmpty($hits);
        self::assertSame(2, $hits[0]['page']);
        self::assertStringContainsString('Sophie Laurent', $hits[0]['excerpt']);
    }
}
