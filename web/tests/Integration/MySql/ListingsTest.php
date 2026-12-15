<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

/**
 * Putting a course on sale (lot 6, palier 6, PR 1): who builds the courses prepares the sheet, the owner or an
 * admin submits it, the super-admin puts it online or refuses it with a reason, and withdraws it; the company is
 * told; a learner reaches nothing; the other company reaches nothing; only the super-admin decides.
 */
final class ListingsTest extends AgentTestCase
{
    private string $base;
    private UserEntity $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
        $this->root = $this->user('root@platform.test');
        $this->root->setRole(Role::ADMIN);
        $this->em()->flush();
    }

    public function testPreparedSubmittedRefusedThenOnline(): void
    {
        [$course, $lessons] = $this->course();
        $sheet = "$this->base/courses/$course/listing";
        $category = $this->category('Bureautique');

        // A blank sheet, its text taken from the course; a learner reaches nothing.
        self::assertSame(403, $this->request('GET', $sheet, $this->c->learner)->getStatusCode());
        $blank = $this->json($this->request('GET', $sheet, $this->c->creator))['data'];
        self::assertSame(['draft', null, 'Apprendre Word.', false, ['Bureautique']], [$blank['status'], $blank['price'], $blank['pitch'], $blank['may_submit'], array_column($blank['categories'], 'name')]);

        // Only owner/admin edits marketplace pricing and listing details; creator is refused.
        self::assertSame(403, $this->request('PUT', $sheet, $this->c->creator, ['price' => 15000])->getStatusCode());
        foreach (['a price too low' => ['price' => 100], 'a price as text' => ['price' => '5000'], 'another category' => ['category' => $this->c->id()], 'a foreign lesson' => ['preview_lessons' => [$this->c->id()]], 'every lesson open' => ['preview_lessons' => $lessons]] as $case => $body) {
            $answer = $this->request('PUT', $sheet, $this->c->owner, $body);
            self::assertSame([422, 'invalid_listing'], [$answer->getStatusCode(), $this->json($answer)['code'] ?? null], $case);
        }
        $saved = $this->json($this->request('PUT', $sheet, $this->c->owner, ['price' => 15000, 'category' => $category, 'preview_lessons' => [$lessons[0]], 'community_open' => true]))['data'];
        self::assertSame([15000, 'Bureautique', [$lessons[0]], true, 'draft'], [$saved['price'], $saved['category']['name'], $saved['preview_lessons'], $saved['community_open'], $saved['status']]);

        // The creator does not submit; the owner does.
        self::assertSame(403, $this->request('POST', "$sheet/submit", $this->c->creator)->getStatusCode());
        $sent = $this->json($this->request('POST', "$sheet/submit", $this->c->owner))['data'];
        self::assertSame('submitted', $sent['status']);

        // Only the super-admin decides; refused with a reason, the company is told.
        self::assertSame(401, $this->request('GET', '/admin/api/market/listings', $this->c->owner)->getStatusCode(), 'the administration is closed to a company');
        $queue = $this->json($this->request('GET', '/admin/api/market/listings', $this->root))['data'];
        self::assertSame([['Insérer un tableau', 15000, 2]], array_map(static fn(array $l): array => [$l['course']['title'], $l['price'], count($l['course']['sections'][0]['lessons'])], $queue['submitted']));
        $id = $queue['submitted'][0]['id'];
        self::assertSame(422, $this->request('POST', "/admin/api/market/listings/$id/reject", $this->root, [])->getStatusCode(), 'a reason is asked');
        $this->request('POST', "/admin/api/market/listings/$id/reject", $this->root, ['reason' => 'Le texte de vitrine est trop court.']);
        $refused = $this->json($this->request('GET', $sheet, $this->c->creator))['data'];
        self::assertSame(['rejected', 'Le texte de vitrine est trop court.'], [$refused['status'], $refused['reason']]);
        $bell = $this->json($this->request('GET', "$this->base/notifications", $this->c->creator))['data'][0];
        self::assertSame(['listing_rejected', "/app/courses/$course?tab=sale"], [$bell['kind'], $bell['href']]);

        // Submitted again, put online; a new price does not send it back to checking.
        $this->request('POST', "$sheet/submit", $this->c->admin);
        $this->request('POST', "/admin/api/market/listings/$id/approve", $this->root, []);
        $this->request('PUT', $sheet, $this->c->owner, ['price' => 12000]);
        $online = $this->json($this->request('GET', $sheet, $this->c->creator))['data'];
        self::assertSame(['live', 12000, null], [$online['status'], $online['price'], $online['reason']]);
        self::assertSame(422, $this->request('POST', "/admin/api/market/listings/$id/approve", $this->root, [])->getStatusCode(), 'online already');

        // Withdrawn by the super-admin, with a reason.
        $this->request('POST', "/admin/api/market/listings/$id/withdraw", $this->root, ['reason' => 'Contenu signalé.']);
        self::assertSame('withdrawn', $this->json($this->request('GET', $sheet, $this->c->creator))['data']['status']);
    }

    public function testWhatASubmissionNeedsAndTheCategories(): void
    {
        [$course] = $this->course(false);
        $sheet = "$this->base/courses/$course/listing";
        $category = $this->category('Bureautique');
        $this->request('PUT', $sheet, $this->c->creator, ['price' => 5000, 'category' => $category]);
        $draft = $this->request('POST', "$sheet/submit", $this->c->owner);
        self::assertSame([422, 'invalid_listing'], [$draft->getStatusCode(), $this->json($draft)['code'] ?? null], 'a draft course is not sold');

        // Two levels of categories; removed, the sheet keeps no category.
        $this->request('POST', '/admin/api/market/categories', $this->root, ['name' => 'Word', 'parent_id' => $category]);
        $word = array_column($this->json($this->request('GET', '/admin/api/market/categories', $this->root))['data'], 'id', 'name')['Word'];
        self::assertSame(422, $this->request('POST', '/admin/api/market/categories', $this->root, ['name' => 'Trop bas', 'parent_id' => $word])->getStatusCode());
        $this->request('PATCH', "/admin/api/market/categories/$word", $this->root, ['name' => 'Microsoft Word']);
        self::assertSame(['Bureautique', 'Microsoft Word'], array_column($this->json($this->request('GET', '/admin/api/market/categories', $this->root))['data'], 'name'));
        $this->request('DELETE', "/admin/api/market/categories/$category", $this->root);
        self::assertNull($this->json($this->request('GET', $sheet, $this->c->creator))['data']['category']);
        self::assertSame(401, $this->request('POST', '/admin/api/market/categories', $this->c->owner, ['name' => 'Moi'])->getStatusCode());
    }

    public function testTheOtherCompany(): void
    {
        [$course] = $this->course();
        $other = $this->company('autre');
        $theirs = "/api/workspaces/{$other->id()}";
        self::assertSame(404, $this->request('GET', "$theirs/courses/$course/listing", $other->creator)->getStatusCode());
        self::assertSame(404, $this->request('PUT', "$theirs/courses/$course/listing", $other->creator, ['price' => 1000])->getStatusCode());
        self::assertSame(404, $this->request('POST', "$theirs/courses/$course/listing/submit", $other->owner)->getStatusCode());
        self::assertSame(404, $this->request('GET', "$this->base/courses/$course/listing", $other->owner)->getStatusCode());
        self::assertSame('draft', $this->json($this->request('GET', "$this->base/courses/$course/listing", $this->c->creator))['data']['status']);
    }

    /** @return array{0: string, 1: list<string>} a course of two text lessons, published if asked, and its lessons */
    private function course(bool $published = true): array
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Insérer un tableau']))['data'];
        $this->request('PATCH', "$this->base/courses/{$course['id']}", $this->c->creator, ['description' => 'Apprendre Word.']);
        $section = "$this->base/courses/{$course['id']}/sections/{$course['sections'][0]['id']}/lessons";
        $this->request('POST', $section, $this->c->creator, ['type' => 'text', 'title' => 'Lire', 'body' => 'Le texte.']);
        $made = $this->json($this->request('POST', $section, $this->c->creator, ['type' => 'text', 'title' => 'Relire', 'body' => 'Encore.']))['data'];
        if ($published) {
            $done = $this->request('PATCH', "$this->base/courses/{$course['id']}", $this->c->creator, ['status' => 'published']);
            self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());
        }

        return [$course['id'], array_column($made['sections'][0]['lessons'], 'id')];
    }

    private function category(string $name): string
    {
        $this->request('POST', '/admin/api/market/categories', $this->root, ['name' => $name]);

        return array_column($this->json($this->request('GET', '/admin/api/market/categories', $this->root))['data'], 'id', 'name')[$name];
    }
}
