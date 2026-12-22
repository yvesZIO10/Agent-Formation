<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

/**
 * Lot 6, palier 1 : the library. A tutorial of the agent with a video ready
 * is filed with its words and its software, made with its first tutorial;
 * archived, it leaves what a creator picks from. The categories of the
 * company have two levels. A learner has no library, and another company
 * finds nothing of it.
 */
final class LibraryTest extends AgentTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    public function testATutorialWithAVideoIsFiledWithItsWordsAndItsSoftware(): void
    {
        self::assertSame([], $this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'], 'nothing without a video');
        $this->trainingRequest();
        self::assertSame([], $this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'], 'a request without a video is not a tutorial');

        $video = $this->readyVideo();
        $items = $this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'];
        self::assertCount(1, $items);
        self::assertSame(
            [$video['request'], null, 'Saisir une facture', false, null, 'excel', $video['asset'], 9000],
            [$items[0]['request_id'], $items[0]['tutorial_id'], $items[0]['title'], $items[0]['archived'], $items[0]['software'], $items[0]['software_kind'], $items[0]['video_id'], $items[0]['duration_ms']],
        );
        self::assertStringContainsString('X-Amz-Signature', (string) $items[0]['poster_url']);

        $saved = $this->request('PATCH', "$this->base/library/{$video['request']}", $this->c->creator, [
            'title' => '  Saisir une facture fournisseur ', 'description' => 'Pour les nouveaux comptables.',
        ]);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        $tutorial = $this->json($saved)['data'];
        self::assertSame(
            ['Saisir une facture fournisseur', 'Pour les nouveaux comptables.', false, 'Excel', 'excel'],
            [$tutorial['title'], $tutorial['description'], $tutorial['archived'], $tutorial['software']['name'], $tutorial['software']['kind']],
        );
        self::assertNotNull($tutorial['tutorial_id']);

        // The software was made with its first tutorial, once.
        $again = $this->readyVideo();
        $this->request('PATCH', "$this->base/library/{$again['request']}", $this->c->admin, ['description' => 'Un second.']);
        self::assertSame(['Excel'], array_column($this->json($this->request('GET', "$this->base/software", $this->c->learner))['data'], 'name'));

        $renamed = $this->json($this->request('PATCH', "$this->base/software/{$tutorial['software']['id']}", $this->c->creator, ['name' => 'Excel 365']))['data'];
        self::assertSame(['Excel 365', 'excel'], [$renamed['name'], $renamed['kind']]);

        $archived = $this->json($this->request('PATCH', "$this->base/library/{$video['request']}", $this->c->creator, ['archived' => true]))['data'];
        self::assertSame([true, 'Saisir une facture fournisseur', 'Excel 365'], [$archived['archived'], $archived['title'], $archived['software']['name']], 'its words stay');
        self::assertSame(
            [false, true],
            array_column($this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'], 'archived'),
            'the latest tutorial first',
        );
        $first = $this->json($this->request('GET', "$this->base/library?limit=1", $this->c->creator));
        self::assertSame([$again['request']], array_column($first['data'], 'request_id'));
        self::assertSame(1, $first['next_offset']);
        $second = $this->json($this->request('GET', "$this->base/library?limit=1&offset=1", $this->c->creator));
        self::assertSame([$video['request']], array_column($second['data'], 'request_id'));
        self::assertNull($second['next_offset']);
        self::assertTrue($second['data'][0]['archived']);
        $gallery = $this->json($this->request('GET', "$this->base/library?limit=1&state=archived&q=excel%20FACTURE", $this->c->creator));
        self::assertSame(1, $gallery['counts']['active']);
        $gallery = $this->json($this->request('GET', "$this->base/library?limit=1&state=archived&q=excel%20FOURNISSEUR", $this->c->creator));
        self::assertSame([2, 1, 0, 1, $video['request']], [$gallery['catalogue'], $gallery['total'], $gallery['counts']['active'], $gallery['counts']['archived'], $gallery['data'][0]['request_id']]);
        $back = $this->json($this->request('PATCH', "$this->base/library/{$video['request']}", $this->c->creator, ['archived' => false, 'software_id' => null]))['data'];
        self::assertSame([false, null], [$back['archived'], $back['software']]);
    }

    public function testTheCategoriesHaveTwoLevels(): void
    {
        $created = $this->request('POST', "$this->base/categories", $this->c->creator, ['name' => ' Comptabilité ']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $parent = $this->json($created)['data'];
        self::assertSame(['Comptabilité', null, 0], [$parent['name'], $parent['parent_id'], $parent['position']]);
        self::assertSame(422, $this->request('POST', "$this->base/categories", $this->c->creator, ['name' => 'Comptabilité'])->getStatusCode(), 'a name once at a level');
        self::assertSame(422, $this->request('POST', "$this->base/categories", $this->c->creator, ['name' => ''])->getStatusCode());

        $child = $this->json($this->request('POST', "$this->base/categories", $this->c->creator, ['name' => 'Factures', 'parent_id' => $parent['id']]))['data'];
        self::assertSame(['Factures', $parent['id'], 0], [$child['name'], $child['parent_id'], $child['position']]);
        $other = $this->json($this->request('POST', "$this->base/categories", $this->c->creator, ['name' => 'Ventes']))['data'];
        self::assertSame(1, $other['position']);
        // The same name under another parent is another heading.
        self::assertSame(201, $this->request('POST', "$this->base/categories", $this->c->creator, ['name' => 'Factures', 'parent_id' => $other['id']])->getStatusCode());
        self::assertSame(422, $this->request('POST', "$this->base/categories", $this->c->creator, ['name' => 'Factures', 'parent_id' => $parent['id']])->getStatusCode());
        $deeper = $this->request('POST', "$this->base/categories", $this->c->creator, ['name' => 'Avoirs', 'parent_id' => $child['id']]);
        self::assertSame(422, $deeper->getStatusCode(), 'two levels, no more');
        self::assertSame(422, $this->request('POST', "$this->base/categories", $this->c->creator, ['name' => 'Avoirs', 'parent_id' => '00000000-0000-7000-8000-000000000000'])->getStatusCode());

        $this->request('PATCH', "$this->base/categories/{$parent['id']}", $this->c->creator, ['name' => 'Finance']);
        $all = $this->json($this->request('GET', "$this->base/categories", $this->c->learner))['data'];
        self::assertEqualsCanonicalizing(['Finance', 'Factures', 'Ventes', 'Factures'], array_column($all, 'name'));

        self::assertSame(204, $this->request('DELETE', "$this->base/categories/{$parent['id']}", $this->c->creator)->getStatusCode());
        $left = $this->json($this->request('GET', "$this->base/categories", $this->c->creator))['data'];
        self::assertEqualsCanonicalizing([['Ventes', null], ['Factures', $other['id']]], array_map(static fn(array $c): array => [$c['name'], $c['parent_id']], $left), 'its sub-category went with it');
    }

    public function testWhatIsWrongIsRefusedAndChangesNothing(): void
    {
        $video = $this->readyVideo();
        $path = "$this->base/library/{$video['request']}";
        $wrong = [
            ['archived' => 'oui'],
            ['title' => ''],
            ['title' => str_repeat('a', 121)],
            ['description' => str_repeat('a', 4001)],
            ['software_id' => '00000000-0000-7000-8000-000000000000'],
            ['software_id' => 'pas-un-identifiant'],
        ];
        foreach ($wrong as $changes) {
            $refused = $this->request('PATCH', $path, $this->c->creator, $changes + ['description' => 'Ne doit pas rester.']);
            self::assertSame(422, $refused->getStatusCode(), json_encode($changes) . (string) $refused->getBody());
        }
        $item = $this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'][0];
        self::assertSame([null, null, false], [$item['tutorial_id'], $item['description'], $item['archived']], 'a refused change files nothing');

        $noVideo = $this->trainingRequest();
        self::assertSame(404, $this->request('PATCH', "$this->base/library/$noVideo", $this->c->creator, ['archived' => true])->getStatusCode());
    }

    public function testALearnerHasNoLibraryAndAnotherCompanyFindsNothing(): void
    {
        $video = $this->readyVideo();
        $category = $this->json($this->request('POST', "$this->base/categories", $this->c->creator, ['name' => 'Comptabilité']))['data'];
        $software = $this->json($this->request('PATCH', "$this->base/library/{$video['request']}", $this->c->creator, ['description' => 'À nous.']))['data']['software'];

        // A learner reads what the catalogue is sorted by, nothing else.
        self::assertSame(200, $this->request('GET', "$this->base/categories", $this->c->learner)->getStatusCode());
        self::assertSame(200, $this->request('GET', "$this->base/software", $this->c->learner)->getStatusCode());
        $closed = [
            ['GET', '/library', []],
            ['PATCH', "/library/{$video['request']}", ['archived' => true]],
            ['POST', '/categories', ['name' => 'Ventes']],
            ['PATCH', "/categories/{$category['id']}", ['name' => 'Ventes']],
            ['DELETE', "/categories/{$category['id']}", []],
            ['PATCH', "/software/{$software['id']}", ['name' => 'Tableur']],
        ];
        foreach ($closed as [$method, $path, $body]) {
            self::assertSame(403, $this->request($method, $this->base . $path, $this->c->learner, $body)->getStatusCode(), "$method $path");
            self::assertSame(401, $this->request($method, $this->base . $path, null, $body)->getStatusCode(), "$method $path, anonymous");
        }

        // Another company: its own library is empty, and ours answers nothing to it.
        $other = $this->company('autre');
        $theirs = "/api/workspaces/{$other->id()}";
        self::assertSame([], $this->json($this->request('GET', "$theirs/library", $other->creator))['data']);
        self::assertSame([], $this->json($this->request('GET', "$theirs/software", $other->creator))['data']);
        self::assertSame([], $this->json($this->request('GET', "$theirs/categories", $other->creator))['data']);
        self::assertSame(404, $this->request('GET', "$this->base/library", $other->creator)->getStatusCode());
        self::assertSame(404, $this->request('PATCH', "$theirs/library/{$video['request']}", $other->creator, ['archived' => true])->getStatusCode(), 'our tutorial through their company');
        self::assertSame(404, $this->request('PATCH', "$theirs/categories/{$category['id']}", $other->creator, ['name' => 'Volé'])->getStatusCode());
        self::assertSame(404, $this->request('PATCH', "$theirs/software/{$software['id']}", $other->creator, ['name' => 'Volé'])->getStatusCode());
        self::assertSame(404, $this->request('DELETE', "$theirs/categories/{$category['id']}", $other->creator)->getStatusCode());

        // Nothing of theirs is filed under what is ours.
        $theirVideo = $this->readyVideo($other);
        $stolen = $this->request('PATCH', "$theirs/library/{$theirVideo['request']}", $other->creator, ['software_id' => $software['id']]);
        self::assertSame(422, $stolen->getStatusCode(), (string) $stolen->getBody());
        $under = $this->request('POST', "$theirs/categories", $other->creator, ['name' => 'Sous la nôtre', 'parent_id' => $category['id']]);
        self::assertSame(422, $under->getStatusCode(), (string) $under->getBody());

        $ours = $this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'];
        self::assertSame([[false, 'À nous.']], array_map(static fn(array $t): array => [$t['archived'], $t['description']], $ours), 'nothing of ours moved');
        self::assertSame(['Comptabilité'], array_column($this->json($this->request('GET', "$this->base/categories", $this->c->creator))['data'], 'name'));
    }
}
