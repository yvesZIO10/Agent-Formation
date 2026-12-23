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
        self::assertSame([['id' => $doc['id'], 'title' => 'Fiche', 'version' => 2]], $list['documents']);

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

        // A document of another thread of the same creator is not found from this one.
        $other = $this->json($this->request('POST', "/api/workspaces/{$this->c->id()}/conversations", $this->c->creator, []))['id'];
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$this->c->id()}/conversations/$other/documents/{$doc['id']}", $this->c->creator)->getStatusCode());
        [$refused, $failed] = $this->tool(['title' => 'x', 'content' => 'y', 'document_id' => $doc['id']], $other);
        self::assertTrue($failed);
        self::assertStringContainsString("n'a pas de document", $refused['error']);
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
    private function tool(array $input, ?string $thread = null, string $name = 'write_document'): array
    {
        $this->em()->clear();
        $result = $this->service(ConversationToolbox::class)->call($name, $this->conversation($thread), $this->em()->find(UserEntity::class, $this->c->creator->getId()), $input);
        $this->em()->clear();

        return $result;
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
