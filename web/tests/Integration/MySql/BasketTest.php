<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AccountOrigin;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;

/**
 * The basket of the market place (lot 6, palier 6, PR 4): kept for an account, the one a visitor kept in their
 * browser joining it; what may not be bought never enters it, and leaves it once bought or withdrawn; one payment
 * for all of it; one's basket is one's own.
 */
final class BasketTest extends PaystackTestCase
{
    private Company $c;
    private UserEntity $root;
    private UserEntity $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->company('vendeur');
        $this->root = $this->user('root@platform.test');
        $this->root->setRole(Role::ADMIN);
        $this->buyer = new UserEntity(new Email('acheteur@exemple.test'), new FirstName('Awa'), new LastName('Diop'), AccountOrigin::BUYER);
        $this->em()->persist($this->buyer);
        $this->em()->flush();
    }

    public function testKeptAddedRemovedAndPaidAtOnce(): void
    {
        $word = $this->onSale($this->c, 'Insérer un tableau', 15000);
        $other = $this->company('autre');
        $excel = $this->onSale($other, 'Filtrer un tableau', 5000);
        $gone = $this->onSale($other, 'Ancienne formation', 3000);
        $this->request('POST', "/admin/api/market/listings/$gone/withdraw", $this->root, ['reason' => 'Retirée.']);

        // A visitor's basket, kept in their browser: the shop window describes what is still on sale.
        $cards = $this->json($this->request('GET', "/api/market/cards?ids=$excel,$gone,nimporte,$word", null))['data'];
        self::assertSame(['Filtrer un tableau', 'Insérer un tableau'], array_column($cards, 'title'), 'in their order, the withdrawn and the junk left out');
        self::assertSame(401, $this->request('GET', '/api/market/basket', null)->getStatusCode());

        // Signed in, it joins the account: twice the same is once; the withdrawn one does not enter.
        $basket = $this->json($this->request('PUT', '/api/market/basket', $this->buyer, ['listings' => [$excel, $gone, $word, $excel, 'x']]))['data'];
        self::assertSame([['Filtrer un tableau', 'Insérer un tableau'], 20000], [array_column($basket['courses'], 'title'), $basket['total']]);
        $basket = $this->json($this->request('PUT', '/api/market/basket', $this->buyer, ['listings' => [$word]]))['data'];
        self::assertCount(2, $basket['courses']);
        $basket = $this->json($this->request('DELETE', "/api/market/basket/$excel", $this->buyer))['data'];
        self::assertSame([['Insérer un tableau'], 15000], [array_column($basket['courses'], 'title'), $basket['total']]);
        $this->request('PUT', '/api/market/basket', $this->buyer, ['listings' => [$excel]]);

        // One's basket is one's own; an employee does not put a course of their company in it.
        $stranger = new UserEntity(new Email('autre@exemple.test'), new FirstName('Ali'), new LastName('Ba'), AccountOrigin::BUYER);
        $this->em()->persist($stranger);
        $this->em()->flush();
        self::assertSame([], $this->json($this->request('GET', '/api/market/basket', $stranger))['data']['courses']);
        self::assertSame(['Filtrer un tableau'], array_column($this->json($this->request('PUT', '/api/market/basket', $this->c->learner, ['listings' => [$word, $excel]]))['data']['courses'], 'title'));

        // Paid at once: what was paid leaves the basket.
        $id = $this->json($this->request('POST', '/api/market/purchases', $this->buyer, ['listings' => [$excel, $word]]))['data']['id'];
        self::assertSame(2_000_000, $this->requestsTo('/transaction/initialize')[0]['body']['amount']);
        $this->transaction("buy-$id", 'success', 2_000_000);
        self::assertSame(200, $this->webhook($this->chargeSuccess("buy-$id"))->getStatusCode());
        self::assertSame([], $this->json($this->request('GET', '/api/market/basket', $this->buyer))['data']['courses']);
        self::assertSame([], $this->json($this->request('PUT', '/api/market/basket', $this->buyer, ['listings' => [$word]]))['data']['courses'], 'bought already: it does not come back');
        self::assertSame(['Filtrer un tableau'], array_column($this->json($this->request('GET', '/api/market/basket', $this->c->learner))['data']['courses'], 'title'), 'another basket is untouched');

        // Withdrawn after it was added: it leaves.
        $this->request('POST', "/admin/api/market/listings/$excel/withdraw", $this->root, ['reason' => 'Retirée.']);
        self::assertSame([], $this->json($this->request('GET', '/api/market/basket', $this->c->learner))['data']['courses']);
    }

    /** A course of two text lessons, published and put online at this price; its sheet. */
    private function onSale(Company $company, string $title, int $price): string
    {
        $base = "/api/workspaces/{$company->id()}";
        $course = $this->json($this->request('POST', "$base/courses", $company->creator, ['title' => $title]))['data'];
        $path = "$base/courses/{$course['id']}";
        foreach (['Lire', 'Relire'] as $lesson) {
            $this->request('POST', "$path/sections/{$course['sections'][0]['id']}/lessons", $company->creator, ['type' => 'text', 'title' => $lesson, 'body' => 'Le texte.']);
        }
        self::assertSame(200, $this->request('PATCH', $path, $company->creator, ['status' => 'published'])->getStatusCode());
        $this->request('POST', '/admin/api/market/categories', $this->root, ['name' => 'Bureautique']);
        $category = array_column($this->json($this->request('GET', '/admin/api/market/categories', $this->root))['data'], 'id', 'name')['Bureautique'];
        $this->request('PUT', "$path/listing", $company->creator, ['price' => $price, 'category' => $category, 'pitch' => 'Apprendre.']);
        $sheet = $this->json($this->request('POST', "$path/listing/submit", $company->owner))['data']['id'];
        self::assertSame(200, $this->request('POST', "/admin/api/market/listings/$sheet/approve", $this->root, [])->getStatusCode());

        return $sheet;
    }
}
