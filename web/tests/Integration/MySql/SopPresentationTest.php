<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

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
        self::assertStringStartsWith('# Titre de la présentation', $read['draft_markdown']);

        $listed = fn (string $kind): array => array_column($this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/knowledge?kind=$kind", $this->c->owner))['data']['items'], 'id');
        $sop = $this->json($this->request('POST', $base, $this->c->owner, []))['data']['id'];
        self::assertSame([$id], $listed('presentation'));
        self::assertSame([$sop], $listed('sop'), 'the « Process SOP » tab leaves the presentations out');

        $patched = $this->request('PATCH', "$base/$id", $this->c->owner, ['sop_meta' => ['layout' => 'document']]);
        self::assertSame(200, $patched->getStatusCode(), (string) $patched->getBody());
        self::assertSame('document', $this->json($this->request('GET', "$base/$id", $this->c->owner))['data']['sop_meta']['layout']);

        self::assertSame('document', $this->json($this->request('GET', "$base/$sop", $this->c->owner))['data']['sop_meta']['layout'], 'a SOP stays a page');
    }
}
