<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

/**
 * Lot 6, palier 1 : the library. A tutorial with a video ready is a draft
 * until a creator publishes it; it is filed under a software, made with its
 * first tutorial, and a category of the company. A learner has no library,
 * and another company finds nothing of it.
 */
final class LibraryTest extends AgentTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    public function testATutorialIsADraftUntilACreatorPublishesIt(): void
    {
        self::assertSame([], $this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'], 'nothing without a video');
        $this->trainingRequest();
        self::assertSame([], $this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'], 'a request without a video is not a tutorial');

        $video = $this->readyVideo();
        $items = $this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'];
        self::assertCount(1, $items);
        self::assertSame(
            [$video['request'], null, 'Saisir une facture', 'draft', null, 'excel', $video['asset'], 9000, false],
            [$items[0]['request_id'], $items[0]['lesson_id'], $items[0]['title'], $items[0]['status'], $items[0]['software'], $items[0]['software_kind'], $items[0]['video_id'], $items[0]['duration_ms'], $items[0]['newer_video']],
        );
        self::assertStringContainsString('X-Amz-Signature', (string) $items[0]['poster_url']);

        $published = $this->request('PATCH', "$this->base/library/{$video['request']}", $this->c->creator, [
            'title' => '  Saisir une facture fournisseur ', 'description' => 'Pour les nouveaux comptables.', 'status' => 'published',
        ]);
        self::assertSame(200, $published->getStatusCode(), (string) $published->getBody());
        $lesson = $this->json($published)['data'];
        self::assertSame(
            ['Saisir une facture fournisseur', 'Pour les nouveaux comptables.', 'published', 'Excel', 'excel'],
            [$lesson['title'], $lesson['description'], $lesson['status'], $lesson['software']['name'], $lesson['software']['kind']],
        );
        self::assertNotNull($lesson['lesson_id']);
        self::assertNotNull($lesson['published_at']);

        // The software was made with its first tutorial, once.
        $again = $this->readyVideo();
        $this->request('PATCH', "$this->base/library/{$again['request']}", $this->c->admin, ['status' => 'published']);
        self::assertSame(['Excel'], array_column($this->json($this->request('GET', "$this->base/software", $this->c->learner))['data'], 'name'));

        foreach (['draft', 'archived'] as $state) {
            $changed = $this->json($this->request('PATCH', "$this->base/library/{$video['request']}", $this->c->creator, ['status' => $state]))['data'];
            self::assertSame([$state, 'Saisir une facture fournisseur'], [$changed['status'], $changed['title']], 'its words stay');
        }
        self::assertSame(
            ['published', 'archived'],
            array_column($this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'], 'status'),
            'the latest tutorial first',
        );
    }

    public function testATutorialIsFiledUnderASoftwareAndACategory(): void
    {
        $video = $this->readyVideo();
        $created = $this->request('POST', "$this->base/categories", $this->c->creator, ['name' => ' Comptabilité ']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $category = $this->json($created)['data'];
        self::assertSame(['Comptabilité', 0], [$category['name'], $category['position']]);
        self::assertSame(422, $this->request('POST', "$this->base/categories", $this->c->creator, ['name' => 'Comptabilité'])->getStatusCode(), 'a name once');
        self::assertSame(422, $this->request('POST', "$this->base/categories", $this->c->creator, ['name' => ''])->getStatusCode());

        $filed = $this->json($this->request('PATCH', "$this->base/library/{$video['request']}", $this->c->creator, ['category_id' => $category['id']]))['data'];
        self::assertSame(['Comptabilité', 'Excel', 'draft'], [$filed['category']['name'], $filed['software']['name'], $filed['status']], 'filed, still a draft');

        $software = $filed['software']['id'];
        $renamed = $this->json($this->request('PATCH', "$this->base/software/$software", $this->c->creator, ['name' => 'Excel 365']))['data'];
        self::assertSame(['Excel 365', 'excel'], [$renamed['name'], $renamed['kind']]);
        $this->request('PATCH', "$this->base/categories/{$category['id']}", $this->c->creator, ['name' => 'Finance']);
        $shown = $this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'][0];
        self::assertSame(['Finance', 'Excel 365'], [$shown['category']['name'], $shown['software']['name']]);

        self::assertSame(204, $this->request('DELETE', "$this->base/categories/{$category['id']}", $this->c->creator)->getStatusCode());
        $left = $this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'][0];
        self::assertSame([null, 'Excel 365'], [$left['category'], $left['software']['name']], 'the lesson stays, without its category');

        $unfiled = $this->json($this->request('PATCH', "$this->base/library/{$video['request']}", $this->c->creator, ['software_id' => null]))['data'];
        self::assertNull($unfiled['software']);
    }

    public function testWhatIsWrongIsRefusedAndChangesNothing(): void
    {
        $video = $this->readyVideo();
        $path = "$this->base/library/{$video['request']}";
        $wrong = [
            ['status' => 'public'],
            ['title' => ''],
            ['title' => str_repeat('a', 121)],
            ['description' => str_repeat('a', 4001)],
            ['category_id' => '00000000-0000-7000-8000-000000000000'],
            ['software_id' => 'pas-un-identifiant'],
        ];
        foreach ($wrong as $changes) {
            $refused = $this->request('PATCH', $path, $this->c->creator, $changes + ['status' => $changes['status'] ?? 'published']);
            self::assertSame(422, $refused->getStatusCode(), json_encode($changes) . (string) $refused->getBody());
        }
        $item = $this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'][0];
        self::assertSame(['draft', null], [$item['status'], $item['lesson_id']], 'nothing was published by a refused change');

        $noVideo = $this->trainingRequest();
        self::assertSame(404, $this->request('PATCH', "$this->base/library/$noVideo", $this->c->creator, ['status' => 'published'])->getStatusCode());
    }

    public function testALearnerHasNoLibraryAndAnotherCompanyFindsNothing(): void
    {
        $video = $this->readyVideo();
        $category = $this->json($this->request('POST', "$this->base/categories", $this->c->creator, ['name' => 'Comptabilité']))['data'];
        $software = $this->json($this->request('PATCH', "$this->base/library/{$video['request']}", $this->c->creator, ['status' => 'published']))['data']['software'];

        // A learner reads what the catalogue is sorted by, nothing else.
        self::assertSame(200, $this->request('GET', "$this->base/categories", $this->c->learner)->getStatusCode());
        self::assertSame(200, $this->request('GET', "$this->base/software", $this->c->learner)->getStatusCode());
        $closed = [
            ['GET', '/library', []],
            ['PATCH', "/library/{$video['request']}", ['status' => 'draft']],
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
        self::assertSame(404, $this->request('PATCH', "$theirs/library/{$video['request']}", $other->creator, ['status' => 'draft'])->getStatusCode(), 'our tutorial through their company');
        self::assertSame(404, $this->request('PATCH', "$theirs/categories/{$category['id']}", $other->creator, ['name' => 'Volé'])->getStatusCode());
        self::assertSame(404, $this->request('PATCH', "$theirs/software/{$software['id']}", $other->creator, ['name' => 'Volé'])->getStatusCode());
        self::assertSame(404, $this->request('DELETE', "$theirs/categories/{$category['id']}", $other->creator)->getStatusCode());

        // Their own tutorial cannot be filed under our category.
        $theirVideo = $this->readyVideo($other);
        $stolen = $this->request('PATCH', "$theirs/library/{$theirVideo['request']}", $other->creator, ['category_id' => $category['id']]);
        self::assertSame(422, $stolen->getStatusCode(), (string) $stolen->getBody());

        $ours = $this->json($this->request('GET', "$this->base/library", $this->c->creator))['data'];
        self::assertSame(['published'], array_column($ours, 'status'), 'nothing of ours moved');
        self::assertSame(['Comptabilité'], array_column($this->json($this->request('GET', "$this->base/categories", $this->c->creator))['data'], 'name'));
    }
}
