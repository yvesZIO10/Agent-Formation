<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Conversation\Application\ConversationToolbox;
use Conversation\Application\ConversationTurns;
use Conversation\Domain\Entities\ConversationEntity;
use Psr\Http\Message\ResponseInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * The documents of the canvas: Claude writes one, the creator edits it, each
 * save is a version, and a save from a version that is not the latest is
 * refused. Only the creator of the thread sees them.
 */
final class ConversationDocumentsTest extends AgentTestCase
{
    private string $thread;

    protected function setUp(): void
    {
        parent::setUp();
        $this->thread = $this->json($this->request('POST', "/api/workspaces/{$this->c->id()}/conversations", $this->c->creator, []))['id'];
    }

    public function testClaudeWritesADocumentThenANewVersionOfIt(): void
    {
        [$result, $failed] = $this->tool(['title' => '  Plan de la formation ', 'content' => "# Plan\n\n- Saisir\n- Vérifier"]);
        self::assertFalse($failed, json_encode($result) ?: '');
        self::assertSame(['Plan de la formation', 1, 'markdown'], [$result['title'], $result['version'], $result['format']]);
        self::assertArrayNotHasKey('content', $result, 'Claude does not read the whole document back');

        [$again] = $this->tool(['title' => 'Plan', 'content' => "# Plan\n\n- Saisir", 'document_id' => $result['id']]);
        self::assertSame([$result['id'], 2], [$again['id'], $again['version']]);

        $read = $this->json($this->request('GET', $this->path("/documents/{$result['id']}"), $this->c->creator))['data'];
        self::assertSame("# Plan\n\n- Saisir", $read['content']);
        self::assertSame([1, 2], array_column($read['versions'], 'number'));
        $first = $this->json($this->request('GET', $this->path("/documents/{$result['id']}?version=1"), $this->c->creator))['data'];
        self::assertSame("# Plan\n\n- Saisir\n- Vérifier", $first['content']);
    }

    public function testASaveIsANewVersionAndAStaleOneIsRefused(): void
    {
        [$doc] = $this->tool(['title' => 'Fiche', 'content' => 'Un']);

        $saved = $this->save($doc['id'], 'Deux', 1);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        self::assertSame([2, 'editor'], [$this->json($saved)['data']['version'], $this->json($saved)['data']['source']]);

        $stale = $this->save($doc['id'], 'Trois', 1);
        self::assertSame(409, $stale->getStatusCode());
        self::assertSame('document_changed', $this->json($stale)['code']);

        // Claude reads what the creator wrote before writing a new version.
        [$read] = $this->tool(['document_id' => $doc['id']], name: 'read_document');
        self::assertSame(['Deux', 2], [$read['content'], $read['version']]);
        [$list] = $this->tool([], name: 'read_document');
        self::assertSame([[$doc['id'], 'Fiche', 2]], array_map(static fn(array $d): array => [$d['id'], $d['title'], $d['version']], $list['documents']));

        $big = $this->save($doc['id'], str_repeat('a', 100_001), 2);
        self::assertSame(422, $big->getStatusCode(), 'bounded in size');
    }

    public function testAPresentationIsTheSameDocumentShownAsSlides(): void
    {
        [$doc] = $this->tool(['title' => 'Accueil', 'content' => "# Bienvenue\n\n---\n\n# Étape 1", 'layout' => 'slides']);
        self::assertSame('slides', $doc['layout']);

        // The layout alone: no new version, the content does not move.
        $laid = $this->request('PUT', $this->path("/documents/{$doc['id']}"), $this->c->creator, ['layout' => 'document']);
        self::assertSame(200, $laid->getStatusCode(), (string) $laid->getBody());
        self::assertSame(['document', 1, "# Bienvenue\n\n---\n\n# Étape 1"], [$this->json($laid)['data']['layout'], $this->json($laid)['data']['version'], $this->json($laid)['data']['content']]);

        $refused = $this->request('PUT', $this->path("/documents/{$doc['id']}"), $this->c->creator, ['layout' => 'poster']);
        self::assertSame(422, $refused->getStatusCode());

        [$plain] = $this->tool(['title' => 'Fiche', 'content' => 'Un']);
        self::assertSame('document', $plain['layout']);
    }

    public function testClaudeWorksOnTheSlidesOfThePresentation(): void
    {
        [$doc] = $this->tool(['title' => 'Accueil', 'content' => "# Un\n\nA\n\n---\n\n# Deux\n\nB", 'layout' => 'slides']);
        [$read] = $this->tool(['document_id' => $doc['id']], name: 'read_document');
        self::assertSame("Thème : minimal\n1. Un\n2. Deux", $read['slides']);

        [$done, $failed] = $this->tool(['document_id' => $doc['id'], 'theme' => 'dark', 'operations' => [['action' => 'move', 'slide' => 2, 'after' => 0]]], name: 'edit_presentation');
        self::assertFalse($failed, json_encode($done) ?: '');
        self::assertSame([$doc['id'], 2, 'slides', "Thème : dark\n1. Deux\n2. Un"], [$done['id'], $done['version'], $done['layout'], $done['slides']]);

        // The design is there for the canvas, never in what Claude reads; a text written again keeps it.
        $content = fn (): string => $this->json($this->request('GET', $this->path("/documents/{$doc['id']}"), $this->c->creator))['data']['content'];
        self::assertStringContainsString('"theme":"dark"', $content());
        [$again] = $this->tool(['document_id' => $doc['id']], name: 'read_document');
        self::assertSame("# Deux\n\nB\n\n---\n\n# Un\n\nA", $again['content']);
        $this->tool(['title' => 'Accueil', 'content' => '# Trois', 'document_id' => $doc['id']]);
        self::assertStringStartsWith("# Trois\n\n<!-- slides-deck:v1\n", $content());
        self::assertStringContainsString('"theme":"dark"', $content());

        // A design is heavier than a text, an unreadable one is not kept.
        $heavy = "# Trois\n\n<!-- slides-deck:v1\n" . json_encode(['slides' => [['notes' => str_repeat('a', 200_000)]]]) . "\n-->\n";
        self::assertSame(200, $this->save($doc['id'], $heavy, 3)->getStatusCode());
        self::assertSame(200, $this->save($doc['id'], "# Trois\n\n<!-- slides-deck:v1\n{cassé\n-->\n", 4)->getStatusCode());
        self::assertSame('# Trois', $content());

        [$page] = $this->tool(['title' => 'Fiche', 'content' => 'Un']);
        [$refused, $failed] = $this->tool(['document_id' => $page['id'], 'theme' => 'dark'], name: 'edit_presentation');
        self::assertTrue($failed);
        self::assertStringContainsString('write_document', $refused['error']);
    }

    public function testAnAnswerOpensInTheCanvas(): void
    {
        $note = $this->service(ConversationTurns::class)->note($this->conversation(), "## Les étapes\n\nOuvrir le logiciel.");
        $created = $this->request('POST', $this->path('/documents'), $this->c->creator, ['message_id' => (string) $note->getId()]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $doc = $this->json($created)['data'];
        self::assertSame('Les étapes', $doc['title']);
        $read = $this->json($this->request('GET', $this->path("/documents/{$doc['id']}"), $this->c->creator))['data'];
        self::assertSame("## Les étapes\n\nOuvrir le logiciel.", $read['content']);
    }

    public function testOnlyTheCreatorOfTheThreadSeesItsDocuments(): void
    {
        [$doc] = $this->tool(['title' => 'Fiche', 'content' => 'Secret']);
        foreach ([$this->c->owner, $this->c->admin, $this->c->learner] as $other) {
            self::assertContains($this->request('GET', $this->path("/documents/{$doc['id']}"), $other)->getStatusCode(), [403, 404]);
            self::assertContains($this->save($doc['id'], 'Pris', 1, $other)->getStatusCode(), [403, 404]);
        }

        // From a thread of theirs, someone else neither reads it nor corrects it, whatever the id they give.
        $theirs = $this->json($this->request('POST', "/api/workspaces/{$this->c->id()}/conversations", $this->c->owner, []))['id'];
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$this->c->id()}/conversations/$theirs/documents/{$doc['id']}", $this->c->owner)->getStatusCode());
        foreach (['read_document' => [], 'write_document' => ['title' => 'x', 'content' => 'y'], 'edit_document' => ['edits' => [['old_text' => 'Secret', 'new_text' => 'Pris']]], 'edit_presentation' => ['theme' => 'dark']] as $name => $input) {
            [$refused, $failed] = $this->tool($input + ['document_id' => $doc['id']], $theirs, $name, $this->c->owner);
            self::assertTrue($failed, $name);
            self::assertStringContainsString('Aucun document du canevas', $refused['error']);
        }
        self::assertSame(['documents' => [], 'other_conversations' => []], $this->tool([], $theirs, 'read_document', $this->c->owner)[0]);
    }

    public function testADocumentIsFoundFromEveryThreadOfItsCreator(): void
    {
        [$doc] = $this->tool(['title' => 'Fiche', 'content' => 'Un']);
        $other = $this->json($this->request('POST', "/api/workspaces/{$this->c->id()}/conversations", $this->c->creator, []))['id'];

        [$list] = $this->tool([], $other, 'read_document');
        self::assertSame([[], [$doc['id']]], [$list['documents'], array_column($list['other_conversations'], 'id')]);
        self::assertSame('Un', $this->tool(['document_id' => $doc['id']], $other, 'read_document')[0]['content']);
        [$edited, $failed] = $this->tool(['document_id' => $doc['id'], 'edits' => [['old_text' => 'Un', 'new_text' => 'Deux']]], $other, 'edit_document');
        self::assertFalse($failed, json_encode($edited) ?: '');
        self::assertSame(200, $this->request('GET', "/api/workspaces/{$this->c->id()}/conversations/$other/documents/{$doc['id']}", $this->c->creator)->getStatusCode(), 'the canvas opens it there');
    }

    public function testACorrectionTouchesNothingElse(): void
    {
        $text = "# Réunion\n\nMardi à 9 h, salle B.\n\n- Budget\n- Budget\n\nMardi, apporter les chiffres.";
        [$doc] = $this->tool(['title' => 'Réunion', 'content' => $text]);
        $edit = fn(array $edits, array $more = []): array => $this->tool(['document_id' => $doc['id'], 'edits' => $edits] + $more, name: 'edit_document');

        [$done, $failed] = $edit([['old_text' => 'Mardi à 9 h', 'new_text' => 'Jeudi à 10 h'], ['old_text' => "- Budget\n- Budget", 'new_text' => "- Budget\n- Calendrier"]]);
        self::assertFalse($failed, json_encode($done) ?: '');
        self::assertSame([2, 2], [$done['version'], $done['replacements']]);
        self::assertSame("# Réunion\n\nJeudi à 10 h, salle B.\n\n- Budget\n- Calendrier\n\nMardi, apporter les chiffres.", $this->read($doc['id']));

        // One that does not fit, and nothing is done, the first included.
        foreach (['absent' => ['Mercredi', "n'est pas dans le document"], 'ambiguous' => ['i', 'fois']] as $case => [$old, $why]) {
            [$refused, $failed] = $edit([['old_text' => 'salle B', 'new_text' => 'salle C'], ['old_text' => $old, 'new_text' => 'x']]);
            self::assertTrue($failed, $case);
            self::assertStringContainsString($why, $refused['error']);
        }
        self::assertTrue($edit([['old_text' => 'salle B', 'new_text' => 'salle B']])[1], 'a version is a change');
        self::assertStringContainsString('salle B', $this->read($doc['id']));

        // Every place at once, then back to the first version: a new one, none is lost.
        $edit([['old_text' => 'Budget', 'new_text' => 'Prix', 'replace_all' => true]]);
        self::assertStringNotContainsString('Budget', $this->read($doc['id']));
        [$back] = $edit([], ['restore_version' => 1]);
        self::assertSame([4, 1, $text], [$back['version'], $back['restored'], $this->read($doc['id'])]);
        [$read] = $this->tool(['document_id' => $doc['id'], 'version' => 2], name: 'read_document');
        self::assertStringContainsString('Jeudi à 10 h', $read['content']);
        self::assertSame([1, 2, 3, 4], array_column($read['versions'], 'number'));
    }

    public function testACorrectionKeepsTheDesignOfTheSlides(): void
    {
        [$doc] = $this->tool(['title' => 'Accueil', 'content' => "# Un\n\nA\n\n---\n\n# Deux\n\nB", 'layout' => 'slides']);
        $this->tool(['document_id' => $doc['id'], 'theme' => 'dark'], name: 'edit_presentation');

        self::assertFalse($this->tool(['document_id' => $doc['id'], 'edits' => [['old_text' => 'B', 'new_text' => 'C']]], name: 'edit_document')[1]);
        self::assertStringContainsString('"theme":"dark"', $this->read($doc['id']));
        self::assertTrue($this->tool(['document_id' => $doc['id'], 'edits' => [['old_text' => '"theme":"dark"', 'new_text' => '"theme":"minimal"']]], name: 'edit_document')[1], 'the design is not text to correct');
    }

    public function testWhatTheCreatorWroteIsNotLostUnderARewrite(): void
    {
        [$doc] = $this->tool(['title' => 'Fiche', 'content' => "Un\n\nDeux"]);
        $this->save($doc['id'], "Un\n\nDeux, écrit par moi", 1);

        [$refused, $failed] = $this->tool(['title' => 'Fiche', 'content' => 'Tout neuf', 'document_id' => $doc['id']]);
        self::assertTrue($failed);
        self::assertStringContainsString('base_version = 2', $refused['error']);
        self::assertStringContainsString('écrit par moi', $this->read($doc['id']));

        self::assertFalse($this->tool(['document_id' => $doc['id'], 'edits' => [['old_text' => 'Un', 'new_text' => 'Une']]], name: 'edit_document')[1]);
        self::assertSame("Une\n\nDeux, écrit par moi", $this->read($doc['id']), 'a correction starts from what they wrote');
        $this->save($doc['id'], 'Encore moi', 3);
        self::assertFalse($this->tool(['title' => 'Fiche', 'content' => 'Tout neuf', 'document_id' => $doc['id'], 'base_version' => 4])[1], 'it read it: it may');
    }

    /** Whoever opens the document asks the other site for its picture, with whatever its address carries: the agent places none. */
    public function testTheAgentShowsNoPictureOfAnotherSite(): void
    {
        $outside = 'https://exemple.ci/logo.png?dit=tout';
        $deck = static fn(string $src): string => "# Un\n\n<!-- slides-deck:v1\n" . json_encode(['slides' => [['elements' => [['type' => 'image', 'src' => $src]]]]], JSON_UNESCAPED_SLASHES) . "\n-->\n";
        foreach (["![Logo]($outside)", '![Logo](<//exemple.ci/logo.png>)', '![Logo](/\\exemple.ci/logo.png)', $deck($outside)] as $content) {
            [$refused, $failed] = $this->tool(['title' => 'Fiche', 'content' => $content]);
            self::assertTrue($failed, $content);
            self::assertStringContainsString('une image vient de DemoBox', $refused['error']);
        }
        self::assertSame([], $this->tool([], name: 'read_document')[0]['documents']);

        $ours = "Un\n\n![Photo](/api/media/1.png)\n\n![Point](data:image/png;base64,AAAA)\n\nVoir [le site]($outside).";
        [$doc, $failed] = $this->tool(['title' => 'Fiche', 'content' => $ours]);
        self::assertFalse($failed, json_encode($doc) ?: '');

        // The creator places one by its address: the agent works around it, and adds none.
        self::assertSame(200, $this->save($doc['id'], "$ours\n\n![Logo]($outside)", 1)->getStatusCode());
        $edit = fn(string $old, string $new): array => $this->tool(['document_id' => $doc['id'], 'edits' => [['old_text' => $old, 'new_text' => $new]]], name: 'edit_document');
        self::assertFalse($edit('Un', 'Deux')[1]);
        self::assertTrue($edit("![Logo]($outside)", '![Logo](https://exemple.ci/autre.png)')[1]);
        self::assertStringContainsString("![Logo]($outside)", $this->read($doc['id']));
    }

    public function testAskingTheAiChecksWhatItIsGiven(): void
    {
        foreach ([
            ['action' => 'improve', 'text' => ''],
            ['action' => 'drop_tables', 'text' => 'Un passage'],
            ['action' => 'custom', 'text' => 'Un passage', 'instruction' => ''],
            ['action' => 'improve', 'text' => str_repeat('a', 20_001)],
        ] as $body) {
            self::assertSame(422, $this->request('POST', $this->path('/assist'), $this->c->creator, $body)->getStatusCode(), json_encode($body) ?: '');
        }
        self::assertContains($this->request('POST', $this->path('/assist'), $this->c->learner, ['action' => 'improve', 'text' => 'Un passage'])->getStatusCode(), [403, 404]);
    }

    /** @return array{0: array<string,mixed>, 1: bool} */
    private function tool(array $input, ?string $thread = null, string $name = 'write_document', ?UserEntity $user = null): array
    {
        $this->em()->clear();
        $result = $this->service(ConversationToolbox::class)->call($name, $this->conversation($thread), $this->em()->find(UserEntity::class, ($user ?? $this->c->creator)->getId()), $input);
        $this->em()->clear();

        return $result;
    }

    /** What the canvas shows of the latest version. */
    private function read(string $id): string
    {
        return $this->json($this->request('GET', $this->path("/documents/$id"), $this->c->creator))['data']['content'];
    }

    private function conversation(?string $thread = null): ConversationEntity
    {
        $conversation = $this->em()->find(ConversationEntity::class, new Id($thread ?? $this->thread));
        self::assertInstanceOf(ConversationEntity::class, $conversation);

        return $conversation;
    }

    private function save(string $id, string $content, int $base, ?UserEntity $user = null): ResponseInterface
    {
        return $this->request('PUT', $this->path("/documents/$id"), $user ?? $this->c->creator, ['content' => $content, 'base' => $base]);
    }

    private function path(string $rest): string
    {
        return "/api/workspaces/{$this->c->id()}/conversations/{$this->thread}$rest";
    }
}
