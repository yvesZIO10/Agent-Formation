<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Assistant\Application\SlideDeck;
use Assistant\Application\SopStudio;
use Doctrine\DBAL\Schema\Schema;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use Learning\Application\DemoBrowserClient;
use Learning\Application\WebinarDeckService;
use Migrations\Version20261223120000;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * « Créer une présentation » in the knowledge base: a document of the SOP editor read as 16:9 slides;
 * the layout is kept in its settings and can be switched back to a page.
 */
final class SopPresentationTest extends AgentTestCase
{
    public function testAPresentationIsASopShownAsSlides(): void
    {
        $base = "/api/workspaces/{$this->c->id()}/knowledge/sop";
        $created = $this->request('POST', $base, $this->c->owner, ['layout' => 'slides']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $id = $this->json($created)['data']['id'];

        $read = $this->json($this->request('GET', "$base/$id", $this->c->owner))['data'];
        self::assertSame('Nouvelle présentation', $read['title']);
        self::assertSame('slides', $read['sop_meta']['layout']);
        self::assertSame('', $read['draft_markdown']);

        $listed = fn (string $kind): array => array_column($this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/knowledge?kind=$kind", $this->c->owner))['data']['items'], 'id');
        $sop = $this->json($this->request('POST', $base, $this->c->owner, []))['data']['id'];
        self::assertSame([$id], $listed('presentation'));
        self::assertSame([$sop], $listed('sop'), 'the « Process SOP » tab leaves the presentations out');

        $patched = $this->request('PATCH', "$base/$id", $this->c->owner, ['sop_meta' => ['layout' => 'document']]);
        self::assertSame(200, $patched->getStatusCode(), (string) $patched->getBody());
        self::assertSame('document', $this->json($this->request('GET', "$base/$id", $this->c->owner))['data']['sop_meta']['layout']);

        self::assertSame('document', $this->json($this->request('GET', "$base/$sop", $this->c->owner))['data']['sop_meta']['layout'], 'a SOP stays a page');
    }

    private function base(): string
    {
        return "/api/workspaces/{$this->c->id()}/knowledge/sop";
    }

    /** What the editor sends: the text, then its design. */
    private function deck(string $markdown = "# Bonjour\n\nTexte", string $html = '<p>dit &quot;oui&quot; &amp; non</p>'): string
    {
        return SlideDeck::join($markdown, (string) json_encode(
            ['theme' => 'dark', 'slides' => [['notes' => 'À dire', 'elements' => [['type' => 'text', 'html' => $html, 'x' => 333]]]]],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
    }

    private function presentation(string $markdown): string
    {
        $id = $this->json($this->request('POST', $this->base(), $this->c->owner, ['layout' => 'slides']))['data']['id'];
        $this->save($id, ['draft_markdown' => $markdown]);

        return $id;
    }

    /**
     * @param array<string,mixed> $patch
     * @return array<string,mixed>
     */
    private function save(string $id, array $patch, int $status = 200): array
    {
        $response = $this->request('PATCH', $this->base() . "/$id", $this->c->owner, $patch);
        self::assertSame($status, $response->getStatusCode(), (string) $response->getBody());

        return $this->json($response)['data'];
    }

    /** @return array<string,mixed> */
    private function read(string $id, ?UserEntity $who = null): array
    {
        return $this->json($this->request('GET', $this->base() . "/$id", $who ?? $this->c->owner))['data'];
    }

    private function publish(string $id): void
    {
        $response = $this->request('POST', $this->base() . "/$id/publish", $this->c->owner, []);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    /** @param array<string,mixed> $input */
    private function tool(string $id, string $name, array $input): void
    {
        $owner = $this->em()->find(UserEntity::class, $this->c->owner->getId());
        $this->service(SopStudio::class)->executeTool($this->c->workspace, $owner, $id, $name, $input);
    }

    public function testTheDesignSurvivesASaveWhateverItsTextHolds(): void
    {
        $id = $this->presentation($this->deck());
        self::assertSame($this->deck(), $this->read($id)['draft_markdown']);

        $row = $this->connection()->fetchAssociative('SELECT draft_text, draft_deck FROM kb_item WHERE id = UNHEX(?)', [str_replace('-', '', $id)]);
        self::assertSame("# Bonjour\n\nTexte", $row['draft_text']);
        self::assertSame(SlideDeck::split($this->deck())[1], $row['draft_deck']);

        // A text sent alone leaves the design, an unreadable design does not replace the good one, an emptied document has none.
        $this->save($id, ['draft_markdown' => '# Autre']);
        self::assertSame($this->deck('# Autre'), $this->read($id)['draft_markdown']);
        $this->save($id, ['draft_markdown' => "# Autre\n\n<!-- slides-deck:v1\n{\"slides\": [cassé\n-->\n"]);
        self::assertSame($this->deck('# Autre'), $this->read($id)['draft_markdown']);
        $this->save($id, ['draft_markdown' => '']);
        self::assertSame('', $this->read($id)['draft_markdown']);
    }

    public function testTheAssistantWorksOnTheSlidesThemselves(): void
    {
        $id = $this->presentation($this->deck());
        $owner = $this->em()->find(UserEntity::class, $this->c->owner->getId());
        $done = $this->service(SopStudio::class)->executeTool($this->c->workspace, $owner, $id, 'edit_slides', ['theme' => 'sage', 'operations' => [
            ['action' => 'add', 'after' => 0, 'content_markdown' => "# Ouverture\n\nPour commencer", 'notes' => 'Saluer'],
            ['action' => 'update', 'slide' => 1, 'title' => 'Bonjour', 'background' => '#0f172a'],
        ]]);
        self::assertSame(1, $done['result']['slide']);
        self::assertStringContainsString('2. Bonjour', $done['result']['slides']);

        $read = $this->read($id);
        [$text, $deck] = SlideDeck::split($read['draft_markdown']);
        self::assertSame("# Ouverture\n\nPour commencer\n\n---\n\n# Bonjour\n\nTexte", rtrim($text));
        $design = json_decode((string) $deck, true);
        self::assertSame(['sage', 'Saluer', '#0f172a', 333], [$design['theme'], $design['slides'][0]['notes'], $design['slides'][1]['bg'], $design['slides'][1]['elements'][0]['x']]);
        self::assertSame('<p>dit &quot;oui&quot; &amp; non</p>', $design['slides'][1]['elements'][0]['html']);

        $prompt = SopStudio::interviewerPrompt($read);
        self::assertStringContainsString("<diapositives>\nThème : sage\n1. Ouverture\n   notes : Saluer\n2. Bonjour", $prompt);

        // A page has no slides to move.
        $this->save($id, ['sop_meta' => ['layout' => 'document']]);
        self::assertStringNotContainsString('<diapositives>', SopStudio::interviewerPrompt($this->read($id)));
        $this->expectException(RuntimeException::class);
        $this->tool($id, 'edit_slides', ['theme' => 'dark']);
    }

    public function testTheAssistantWritesOnTheSlidesWithoutTouchingTheirDesign(): void
    {
        $text = "# Bonjour\n\nTexte\n\n---\n\n# Contrôle\n\nAvant";
        $id = $this->presentation($this->deck($text));

        $this->tool($id, 'upsert_sop_section', ['heading' => 'Contrôle', 'body_markdown' => 'Après']);
        self::assertSame($this->deck("# Bonjour\n\nTexte\n\n---\n\n# Contrôle\n\nAprès"), $this->read($id)['draft_markdown']);

        $this->tool($id, 'upsert_sop_section', ['heading' => 'Bilan', 'body_markdown' => 'Fini']);
        $this->tool($id, 'append_sop_step', ['step_title' => 'Relire', 'details' => 'Deux fois', 'section_heading' => 'Bilan']);
        [$markdown, $deck] = SlideDeck::split($this->read($id)['draft_markdown']);
        self::assertSame(SlideDeck::split($this->deck())[1], $deck);
        $slides = SlideDeck::slides($markdown);
        self::assertCount(3, $slides, $markdown);
        self::assertStringStartsWith('# Bilan', $slides[2]);
        self::assertStringContainsString('Relire', $slides[2]);

        $this->tool($id, 'replace_sop_document', ['content_markdown' => '# Tout neuf']);
        self::assertSame($this->deck('# Tout neuf'), $this->read($id)['draft_markdown']);

        $prompt = SopStudio::interviewerPrompt($this->read($id));
        self::assertStringNotContainsString('slides-deck', $prompt);
        self::assertStringContainsString('PRÉSENTATION', $prompt);
    }

    public function testOnlyTheTextIsIndexed(): void
    {
        $id = $this->presentation($this->deck());
        $this->publish($id);
        $passages = $this->connection()->fetchFirstColumn('SELECT body FROM kb_chunk WHERE item_id = UNHEX(?)', [str_replace('-', '', $id)]);
        self::assertNotSame([], $passages);
        self::assertStringNotContainsString('"elements"', implode("\n", $passages));

        $read = $this->read($id);
        self::assertSame($this->deck(), $read['published_markdown']);
        self::assertFalse($read['has_unpublished_changes']);
        $this->save($id, ['draft_markdown' => $this->deck(html: '<p>déplacé</p>')]);
        self::assertTrue($this->read($id)['has_unpublished_changes'], 'a design changed alone is a change');
    }

    public function testAVersionComesBackWithItsOwnDesign(): void
    {
        $id = $this->presentation('# Page simple');
        $this->publish($id);
        $this->save($id, ['draft_markdown' => $this->deck()]);
        $this->publish($id);

        $restore = fn(int $version) => $this->request('POST', $this->base() . "/$id/versions/$version/restore", $this->c->owner, [])->getStatusCode();
        self::assertSame(200, $restore(1));
        self::assertSame('# Page simple', $this->read($id)['draft_markdown']);
        self::assertSame(200, $restore(2));
        self::assertSame($this->deck(), $this->read($id)['draft_markdown']);
    }

    public function testTwoSavesFromTheSameRevisionNeverEraseEachOther(): void
    {
        $id = $this->presentation('# Départ');
        $rev = $this->read($id)['draft_rev'];
        $light = $this->save($id, ['draft_markdown' => '# Awa', 'base_rev' => $rev, 'light' => true]);
        self::assertSame($rev + 1, $light['draft_rev']);
        self::assertArrayNotHasKey('versions', $light);
        self::assertArrayNotHasKey('messages', $light);

        $conflict = $this->save($id, ['draft_markdown' => '# Binta', 'base_rev' => $rev], 409);
        self::assertSame('# Awa', $conflict['sop']['draft_markdown']);
        self::assertSame('# Awa', $this->read($id)['draft_markdown']);
        $this->save($id, ['draft_markdown' => '# Binta', 'force' => true]);
        self::assertSame('# Binta', $this->read($id)['draft_markdown']);

        // The assistant rewrites the whole document from the one it was given: not over a newer one.
        $studio = $this->service(SopStudio::class);
        $given = new \ReflectionProperty(SopStudio::class, 'readRevisions');
        $given->setValue($studio, [$id => $rev]);
        try {
            $this->tool($id, 'replace_sop_document', ['content_markdown' => '# Agent']);
            self::fail('An older document must not replace a newer one.');
        } catch (RuntimeException) {
            self::assertSame('# Binta', $this->read($id)['draft_markdown']);
        } finally {
            $given->setValue($studio, []);
        }
    }

    public function testAReaderNeverSeesWhatIsNotPublished(): void
    {
        $id = $this->presentation("# Bonjour\n\nTexte publié");
        // A board without its proportions used to make the save fail.
        $board = ['id' => 'b1', 'name' => 'Planche secrète', 'sourceText' => 'source confidentielle', 'contentMarkdown' => 'x'];
        $this->save($id, ['learner_visible' => true, 'sop_meta' => ['layout' => 'slides', 'visual_boards' => [$board]]]);
        $this->publish($id);
        self::assertSame('16:9', $this->read($id)['sop_meta']['visual_boards'][0]['aspectRatio']);
        $this->save($id, ['draft_markdown' => "# Bonjour\n\nPrime de 900 000"]);

        $learner = $this->c->learner;
        $granted = $this->request('PUT', $this->base() . "/$id/access", $this->c->owner, ['rules' => [['grantee_type' => 'user', 'grantee_id' => (string) $learner->getId()->getValue(), 'level' => 'read']]]);
        self::assertSame(200, $granted->getStatusCode(), (string) $granted->getBody());

        $comments = $this->base() . "/$id/comments";
        foreach (['Prime de 900 000' => 'Trop ?', 'Texte **publié**' => 'Bien', '' => 'Merci'] as $quote => $body) {
            self::assertLessThan(300, $this->request('POST', $comments, $this->c->owner, ['body' => $body, 'quote' => (string) $quote])->getStatusCode());
        }
        $seen = fn(array $threads): array => array_column($threads, 'body');
        self::assertEqualsCanonicalizing(['Bien', 'Merci'], $seen($this->json($this->request('GET', $comments, $learner))['data']));
        $answered = $this->json($this->request('POST', $comments, $learner, ['body' => 'Question']))['data'];
        self::assertEqualsCanonicalizing(['Bien', 'Merci', 'Question'], $seen($answered['comments']));
        self::assertCount(4, $this->json($this->request('GET', $comments, $this->c->owner))['data']);

        $portal = "/api/workspaces/{$this->c->id()}/learner/sops";
        foreach ([$this->base() . "/$id", $portal, "$portal/$id"] as $path) {
            $answer = $this->request('GET', $path, $learner);
            self::assertSame(200, $answer->getStatusCode(), $path);
            self::assertStringContainsString('Bonjour', (string) $answer->getBody(), $path);
            self::assertStringNotContainsString('confidentielle', (string) $answer->getBody(), $path);
            self::assertStringNotContainsString('900 000', (string) $answer->getBody(), $path);
        }
    }

    public function testTheDesignsAlreadyStoredMoveToTheirColumn(): void
    {
        $id = $this->presentation('# Départ');
        $this->publish($id);
        $key = [str_replace('-', '', $id)];
        $db = $this->connection();
        // As stored before: a good design, one broken by a save, and a text written after the design.
        $broken = "# Bonjour\n\n<!-- slides-deck:v1\n{\"slides\":[\"\"cassé\"\"]}\n-->";
        $db->executeStatement('UPDATE kb_item SET draft_text = ?, extracted_text = ? WHERE id = UNHEX(?)', [rtrim($this->deck()) . "\n\n## Ajout", $broken, ...$key]);
        $db->executeStatement('UPDATE kb_item_version SET content_markdown = ? WHERE item_id = UNHEX(?)', [$this->deck(), ...$key]);

        require_once __DIR__ . '/../../../migrations/Version20261223120000.php';
        (new Version20261223120000($db, new NullLogger()))->postUp(new Schema());

        $row = $db->fetchAssociative('SELECT draft_text, draft_deck, extracted_text, published_deck, rag_status FROM kb_item WHERE id = UNHEX(?)', $key);
        $design = SlideDeck::split($this->deck())[1];
        self::assertSame(["# Bonjour\n\nTexte\n\n## Ajout", $design, '# Bonjour', '{"slides":[""cassé""]}', 'pending'], array_values($row));
        self::assertSame(["# Bonjour\n\nTexte", $design], $db->fetchNumeric('SELECT content_markdown, deck FROM kb_item_version WHERE item_id = UNHEX(?)', $key));
    }

    /**
     * Runs `$do` with a renderer that answers a PDF of `$pages` pages, or is down for 0, and gives the pages it was sent.
     *
     * @return list<string>
     */
    private function printing(int $pages, callable $do): array
    {
        $fake = new class ($pages) implements ClientInterface {
            /** @var list<string> */
            public array $html = [];

            public function __construct(private int $pages)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->html[] = json_decode((string) $request->getBody(), true)['html'];
                $kids = implode(' ', array_map(static fn(int $n): string => ($n + 2) . ' 0 R', range(1, max(1, $this->pages))));
                $pdf = "%PDF-1.4\n1 0 obj\n<</Type/Catalog/Pages 2 0 R>>\nendobj\n2 0 obj\n<</Type/Pages/Count {$this->pages}/Kids[{$kids}]>>\nendobj\n";
                for ($n = 1; $n <= $this->pages; $n++) {
                    $pdf .= ($n + 2) . " 0 obj\n<</Type/Page/Parent 2 0 R/MediaBox[0 0 960 540]>>\nendobj\n";
                }

                return new Response((new StreamFactory())->createStream($this->pages > 0 ? "{$pdf}trailer\n<</Root 1 0 R>>\n%%EOF" : 'down'), $this->pages > 0 ? 200 : 503);
            }
        };
        $client = $this->service(DemoBrowserClient::class);
        $http = new \ReflectionProperty(DemoBrowserClient::class, 'http');
        $real = $http->getValue($client);
        // Made by the build of the front end, which the image of the tests does not run.
        $bundle = dirname(__DIR__, 3) . '/public/assets/slides-pdf-bundle.iife.js';
        $made = !is_file($bundle);
        if ($made) {
            @mkdir(dirname($bundle), 0775, true);
            file_put_contents($bundle, '/* slides */');
        }
        $http->setValue($client, $fake);
        try {
            $do();
        } finally {
            $http->setValue($client, $real);
            if ($made) {
                unlink($bundle);
            }
        }

        return $fake->html;
    }

    /** @return array{deck: string, images: array<string, string>} What the page that draws the slides holds. */
    private static function drawn(string $html): array
    {
        self::assertSame(1, preg_match('#id="slides-data">(.*?)</script>#s', $html, $m));

        return json_decode($m[1], true, flags: JSON_THROW_ON_ERROR);
    }

    public function testAReaderDownloadsThePublishedSlidesWithTheirPictures(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $file = tempnam(sys_get_temp_dir(), 'png');
        file_put_contents($file, $png);
        $sent = $this->request('POST', "/api/workspaces/{$this->c->id()}/knowledge/files", $this->c->owner, files: ['files' => [new \Laminas\Diactoros\UploadedFile($file, strlen($png), UPLOAD_ERR_OK, 'logo.png', 'image/png')]]);
        self::assertLessThan(300, $sent->getStatusCode(), (string) $sent->getBody());
        $image = $this->connection()->fetchOne("SELECT LOWER(BIN_TO_UUID(id)) FROM kb_item WHERE kind = 'image' ORDER BY created_at DESC LIMIT 1");
        $src = "/api/workspaces/{$this->c->id()}/knowledge/items/{$image}/file";

        $id = $this->presentation($this->deck(html: "<p>Publié </script></p><img src='{$src}'>"));
        // The picture is seen on the screen by those who read the slides, once they are published, and by nobody else.
        $picture = fn(): int => $this->request('GET', $src, $this->c->learner)->getStatusCode();
        self::assertSame(404, $picture());
        $this->publish($id);
        self::assertSame(404, $picture());
        $this->save($id, ['draft_markdown' => $this->deck(html: '<p>Prime secrète</p>')]);
        $this->request('PUT', $this->base() . "/$id/access", $this->c->owner, ['rules' => [['grantee_type' => 'user', 'grantee_id' => (string) $this->c->learner->getId()->getValue(), 'level' => 'read']]]);
        self::assertSame(200, $picture());

        $pdf = fn(): ResponseInterface => $this->request('GET', $this->base() . "/$id/pdf", $this->c->learner);
        [$html] = $this->printing(1, function () use ($pdf): void {
            $answer = $pdf();
            self::assertSame(200, $answer->getStatusCode(), (string) $answer->getBody());
            self::assertStringContainsString('presentation-', $answer->getHeaderLine('Content-Disposition'));
        });
        $drawn = self::drawn($html);
        self::assertStringContainsString('Publié </script>', $drawn['deck']);
        self::assertStringNotContainsString('secrète', $html);
        self::assertSame([$src => 'data:image/png;base64,' . base64_encode($png)], $drawn['images']);

        // Without the renderer there is no presentation to give, and never its text in the place of it.
        $this->printing(0, function () use ($pdf): void {
            $answer = $pdf();
            self::assertGreaterThanOrEqual(400, $answer->getStatusCode());
            self::assertStringContainsString('momentanément indisponible', json_encode($this->json($answer), JSON_UNESCAPED_UNICODE));
        });
    }

    public function testAnAgentLiveShowsThePublishedSlidesAndSaysTheirNotes(): void
    {
        $id = $this->presentation($this->deck());
        $webinars = "/api/workspaces/{$this->c->id()}/webinars";
        $webinar = $this->json($this->request('POST', $webinars, $this->c->creator, ['title' => 'Session', 'agent_mode' => 'webinar']))['data']['id'];
        $prepare = fn(): ResponseInterface => $this->request('POST', "$webinars/$webinar/deck/prepare", $this->c->creator, ['kb_item_id' => $id]);
        self::assertStringContainsString('Publiez d’abord', json_encode($this->json($prepare()), JSON_UNESCAPED_UNICODE));

        $this->publish($id);
        $this->printing(1, function () use ($prepare, $id): void {
            $answer = $prepare();
            self::assertSame(200, $answer->getStatusCode(), (string) $answer->getBody());
            $config = $this->json($answer)['data']['webinar_config'];
            self::assertSame([1, 1, 'À dire'], [$config['deck_version'], count($config['deck_pages']), $config['deck_pages'][0]['speaker_script']]);
            self::assertSame($id, $this->json($answer)['data']['deck_kb_item_id']);
        });
        // The time of the questions changed alone leaves the slides in place.
        $changed = $this->json($this->request('PATCH', "$webinars/$webinar", $this->c->creator, ['webinar_config' => ['qa_duration_min' => 9]]))['data']['webinar_config'];
        self::assertSame([9, 1, 1], [$changed['qa_duration_min'], $changed['deck_version'], count($changed['deck_pages'])]);

        $decks = $this->service(WebinarDeckService::class);
        $shown = $decks->readDeckPdf($this->c->id(), $id, 1);
        self::assertStringStartsWith('%PDF-', $shown['bytes'] ?? '');
        self::assertNull($decks->readDeckPdf($this->c->id(), $id), 'a presentation has no file of its own');
        self::assertNull($decks->readDeckPdf((string) Uuid::uuid4(), $id, 1));

        // Kept for the owner alone: another creator cannot show it.
        $this->request('PUT', $this->base() . "/$id/access", $this->c->owner, ['rules' => [['grantee_type' => 'user', 'grantee_id' => (string) $this->c->owner->getId()->getValue(), 'level' => 'read']]]);
        $this->connection()->executeStatement('UPDATE kb_item SET learner_visible = 0 WHERE id = UNHEX(?)', [str_replace('-', '', $id)]);
        self::assertStringContainsString('pas accès', json_encode($this->json($prepare()), JSON_UNESCAPED_UNICODE));

        self::assertLessThan(300, $this->request('DELETE', "/api/workspaces/{$this->c->id()}/knowledge/items/$id", $this->c->owner)->getStatusCode());
        self::assertNull($decks->readDeckPdf($this->c->id(), $id, 1));
    }

    public function testAnAgentLiveFollowsAPresentationPublishedAgain(): void
    {
        $deck = static fn(string ...$notes): string => SlideDeck::join('# Bonjour', (string) json_encode(['theme' => 'dark', 'slides' => array_map(
            static fn(string $id, string $note): array => ['id' => $id, 'notes' => $note, 'elements' => []],
            array_keys($notes),
            $notes,
        )], JSON_UNESCAPED_UNICODE));
        $id = $this->presentation($deck(a: 'Note A', b: 'Note B'));
        $this->publish($id);
        $webinars = "/api/workspaces/{$this->c->id()}/webinars";
        $webinar = $this->json($this->request('POST', $webinars, $this->c->creator, ['title' => 'Session', 'agent_mode' => 'webinar']))['data']['id'];
        $this->printing(2, fn() => self::assertSame(200, $this->request('POST', "$webinars/$webinar/deck/prepare", $this->c->creator, ['kb_item_id' => $id])->getStatusCode()));
        $config = fn(): array => $this->json($this->request('GET', "$webinars/$webinar", $this->c->creator))['data']['webinar_config'];
        $pages = $config()['deck_pages'];
        $pages[1]['speaker_script'] = 'Mon texte';
        $this->request('PATCH', "$webinars/$webinar", $this->c->creator, ['webinar_config' => ['deck_pages' => $pages]]);

        $follow = fn(): array => $this->service(WebinarDeckService::class)->followPublications();
        self::assertSame([], $this->printing(0, $follow), 'nothing was published');
        // A new slide first, a new note on the first one, a new note on the one edited by hand.
        $this->save($id, ['draft_markdown' => $deck(c: 'Note C', a: 'Note A2', b: 'Note B2')]);
        $this->publish($id);

        $key = [str_replace('-', '', $webinar)];
        $this->connection()->executeStatement("INSERT INTO webinar_registration (id, webinar_id, workspace_id, email, source, access_token_hash, registered_at, last_seen_at) SELECT UNHEX(REPLACE(UUID(), '-', '')), id, workspace_id, 'x@demo.test', 'direct', SHA2('x', 256), UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM webinar WHERE id = UNHEX(?)", $key);
        self::assertSame([], $this->printing(0, $follow), 'someone is in the room');
        $this->connection()->executeStatement('UPDATE webinar_registration SET last_seen_at = UTC_TIMESTAMP() - INTERVAL 11 MINUTE WHERE webinar_id = UNHEX(?)', $key);

        self::assertCount(1, $this->printing(0, $follow), 'the renderer is down');
        self::assertSame(1, $config()['deck_version'], 'the session keeps the slides it had');

        self::assertCount(1, $this->printing(3, $follow));
        $now = $config();
        self::assertSame([2, ['Note C', 'Note A2', 'Mon texte']], [$now['deck_version'], array_column($now['deck_pages'], 'speaker_script')]);
        self::assertStringStartsWith('%PDF-', $this->service(WebinarDeckService::class)->readDeckPdf($this->c->id(), $id, 2)['bytes'] ?? '');
        self::assertSame([], $this->printing(0, $follow), 'once');
    }
}
