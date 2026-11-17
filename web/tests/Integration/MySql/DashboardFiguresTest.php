<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

/**
 * The figures of the platform and of each company, for the super-admin alone (lot 6, palier 7, PR 1): published
 * courses, learners active over 30 days, courses finished, courses on sale, sales net of refunds, commission.
 */
final class DashboardFiguresTest extends AgentTestCase
{
    private UserEntity $root;
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
        $this->root = $this->user('root@platform.test');
        $this->root->setRole(Role::ADMIN);
        $this->em()->flush();
    }

    public function testTheFiguresOfThePlatformAndOfEachCompany(): void
    {
        $quiet = $this->company('calme');
        [$course, $lessons] = $this->course('Insérer un tableau');
        $this->course('Brouillon', publish: false);

        // A learner follows and finishes; another starts.
        $catalogue = "$this->base/catalogue/$course";
        foreach ([$this->c->learner, $this->c->creator] as $who) {
            $this->request('POST', "$catalogue/enrollment", $who);
        }
        foreach ($lessons as $lesson) {
            $this->request('PUT', "$catalogue/lessons/$lesson/progress", $this->c->learner, ['completed' => true]);
        }
        $this->request('PUT', "$catalogue/lessons/{$lessons[0]}/progress", $this->c->creator, ['completed' => true]);

        // On sale, two paid sales; one refunded.
        $listing = $this->onSale($course);
        $this->sold($course, $listing, 15000, 3000);
        $refunded = $this->sold($course, $listing, 15000, 3000);
        $this->connection()->insert('purchase_refund', ['id' => Uuid::uuid7()->getBytes(), 'purchase_item_id' => $refunded, 'status' => 'sent', 'reason' => 'Erreur.', 'created_at' => time()], ['id' => ParameterType::BINARY, 'purchase_item_id' => ParameterType::BINARY]);

        // Only the super-admin reaches them.
        self::assertSame(401, $this->request('GET', '/admin/api/dashboard/figures', $this->c->owner)->getStatusCode());
        $data = $this->json($this->request('GET', '/admin/api/dashboard/figures', $this->root))['data'];
        $p = $data['platform'];
        self::assertSame([1, 1, 2, 1, 1, 1, 1, 15000, 3000], [$p['teaching'], $p['courses'], $p['active'], $p['completed'], $p['completed_recent'], $p['on_sale'], $p['sales'], $p['sold'], $p['commission']]);
        self::assertSame(30, $data['active_days']);

        $rows = array_column($data['companies'], null, 'name');
        self::assertSame([1, 2, 1, 1, 15000, 3000], [$rows['Societe agent']['courses'], $rows['Societe agent']['active'], $rows['Societe agent']['completed'], $rows['Societe agent']['on_sale'], $rows['Societe agent']['sold'], $rows['Societe agent']['commission']]);
        self::assertSame([0, 0, 0], [$rows['Societe calme']['courses'], $rows['Societe calme']['active'], $rows['Societe calme']['sold']]);
        self::assertSame(4, $rows['Societe calme']['members'], 'the owner, an admin, a creator, a learner');
        self::assertSame('Societe agent', $data['companies'][0]['name'], 'the most active first');

        // One company, for its sheet; an unknown one is not found.
        $one = $this->json($this->request('GET', "/admin/api/dashboard/figures/{$this->c->id()}", $this->root))['data'];
        self::assertSame(['Societe agent', 15000], [$one['name'], $one['sold']]);
        self::assertSame(404, $this->request('GET', '/admin/api/dashboard/figures/' . Uuid::uuid7()->toString(), $this->root)->getStatusCode());
        self::assertSame(401, $this->request('GET', "/admin/api/dashboard/figures/{$quiet->id()}", $quiet->owner)->getStatusCode());
    }

    /** @return array{0: string, 1: list<string>} a course of two text lessons, published unless asked, and its lessons */
    private function course(string $title, bool $publish = true): array
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => $title]))['data'];
        $path = "$this->base/courses/{$course['id']}";
        $section = "$path/sections/{$course['sections'][0]['id']}/lessons";
        $this->request('POST', $section, $this->c->creator, ['type' => 'text', 'title' => 'Lire', 'body' => 'Le texte.']);
        $made = $this->json($this->request('POST', $section, $this->c->creator, ['type' => 'text', 'title' => 'Relire', 'body' => 'Encore.']))['data'];
        if ($publish) {
            self::assertSame(200, $this->request('PATCH', $path, $this->c->creator, ['status' => 'published'])->getStatusCode());
        }

        return [$course['id'], array_column($made['sections'][0]['lessons'], 'id')];
    }

    private function onSale(string $course): string
    {
        $this->request('POST', '/admin/api/market/categories', $this->root, ['name' => 'Bureautique']);
        $category = array_column($this->json($this->request('GET', '/admin/api/market/categories', $this->root))['data'], 'id', 'name')['Bureautique'];
        $this->request('PUT', "$this->base/courses/$course/listing", $this->c->creator, ['price' => 15000, 'category' => $category, 'pitch' => 'Apprendre.']);
        $sheet = $this->json($this->request('POST', "$this->base/courses/$course/listing/submit", $this->c->owner))['data']['id'];
        $this->request('POST', "/admin/api/market/listings/$sheet/approve", $this->root, []);

        return $sheet;
    }

    /** A paid line of a purchase; its id. */
    private function sold(string $course, string $listing, int $price, int $commission): string
    {
        $purchase = Uuid::uuid7();
        $line = Uuid::uuid7();
        $db = $this->connection();
        $db->insert('purchase', ['id' => $purchase->getBytes(), 'user_id' => null, 'reference' => 'buy-' . $purchase, 'status' => 'paid', 'total' => $price, 'fees' => 0, 'paid_at' => time(), 'created_at' => time()], ['id' => ParameterType::BINARY]);
        $db->insert('purchase_item', ['id' => $line->getBytes(), 'purchase_id' => $purchase->getBytes(), 'workspace_id' => $this->c->workspace->getId()->getValue()->getBytes(), 'course_id' => Uuid::fromString($course)->getBytes(), 'listing_id' => Uuid::fromString($listing)->getBytes(), 'title' => 'Insérer un tableau', 'price' => $price, 'commission' => $commission, 'fee_share' => 0, 'created_at' => time()], ['id' => ParameterType::BINARY, 'purchase_id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'course_id' => ParameterType::BINARY, 'listing_id' => ParameterType::BINARY]);

        return $line->getBytes();
    }
}
