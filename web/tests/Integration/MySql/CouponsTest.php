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
 * The coupons of the market place (lot 6, palier 6, PR 6): made by who prepares the sheet of sale, from 1 to 90 %,
 * with a last day and a number of uses if wanted; typed in the basket, they lower what is paid, the line of the
 * purchase keeping the price it was taken from; used, they count; past their day or their uses, they no longer
 * apply. Nothing of them reaches another company.
 */
final class CouponsTest extends PaystackTestCase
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
        $this->buyer = $this->buyer('acheteur@exemple.test');
        $this->em()->flush();
    }

    public function testMadeByWhoPreparesTheSheetAndCheckedFirst(): void
    {
        [$course, $listing] = $this->onSale($this->c, 'Insérer un tableau', 15000);
        $coupons = "/api/workspaces/{$this->c->id()}/courses/$course/listing/coupons";
        foreach ([
            'a code too short' => ['code' => 'AB', 'percent' => 20],
            'a code with spaces' => ['code' => 'RENTREE 20', 'percent' => 20],
            'no reduction' => ['code' => 'ZERO', 'percent' => 0],
            'over 90 %' => ['code' => 'TOUT', 'percent' => 91],
            'a reduction as text' => ['code' => 'TEXTE', 'percent' => '20'],
            'a last day gone' => ['code' => 'PASSE', 'percent' => 20, 'ends_on' => '2020-01-01'],
            'no use' => ['code' => 'AUCUN', 'percent' => 20, 'max_uses' => 0],
        ] as $case => $body) {
            $answer = $this->request('POST', $coupons, $this->c->creator, $body);
            self::assertSame([422, 'invalid_coupon'], [$answer->getStatusCode(), $this->json($answer)['code'] ?? null], $case);
        }
        $made = $this->json($this->request('POST', $coupons, $this->c->creator, ['code' => 'rentree20', 'percent' => 20, 'ends_on' => date('Y-m-d'), 'max_uses' => 2]))['data'];
        self::assertSame([['RENTREE20', 20, date('Y-m-d'), 2, 0, true]], array_map(static fn(array $c): array => [$c['code'], $c['percent'], $c['ends_on'], $c['max_uses'], $c['uses'], $c['valid']], $made));
        self::assertSame(422, $this->request('POST', $coupons, $this->c->admin, ['code' => 'RENTREE20', 'percent' => 10])->getStatusCode(), 'one code a course');

        // A learner reaches nothing; another company neither.
        self::assertSame(403, $this->request('GET', $coupons, $this->c->learner)->getStatusCode());
        $other = $this->company('autre');
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$other->id()}/courses/$course/listing/coupons", $other->owner)->getStatusCode());
        self::assertSame(404, $this->request('GET', $coupons, $other->owner)->getStatusCode());
        self::assertSame(404, $this->request('DELETE', "/api/workspaces/{$other->id()}/courses/$course/listing/coupons/{$made[0]['id']}", $other->owner)->getStatusCode());
        self::assertCount(1, $this->json($this->request('GET', $coupons, $this->c->owner))['data']);
        self::assertSame($listing, $this->json($this->request('GET', "/api/market/cards?ids=$listing", null))['data'][0]['id']);
    }

    public function testTypedInTheBasketPaidLowerAndCounted(): void
    {
        [$course, $word] = $this->onSale($this->c, 'Insérer un tableau', 15000);
        $other = $this->company('autre');
        [, $excel] = $this->onSale($other, 'Filtrer un tableau', 5000);
        $coupons = "/api/workspaces/{$this->c->id()}/courses/$course/listing/coupons";
        $this->request('POST', $coupons, $this->c->creator, ['code' => 'RENTREE20', 'percent' => 33, 'max_uses' => 1]);

        // Seen in the basket: the course it belongs to only, the reduction rounded down for the buyer.
        $cards = $this->json($this->request('GET', "/api/market/cards?ids=$word,$excel&coupon=rentree20", null))['data'];
        self::assertSame([[10050, 15000, true], [5000, 5000, false]], array_map(static fn(array $c): array => [$c['price'], $c['list_price'], $c['coupon'] !== null], $cards));
        $wrong = $this->request('GET', "/api/market/cards?ids=$excel&coupon=RENTREE20", null);
        self::assertSame([422, 'invalid_coupon'], [$wrong->getStatusCode(), $this->json($wrong)['code'] ?? null], 'a code of another course');
        self::assertSame(422, $this->request('GET', "/api/market/cards?ids=$word&coupon=INCONNU", null)->getStatusCode());

        // Paid lower; the line keeps the price it was taken from; the commission on what was paid.
        $id = $this->json($this->request('POST', '/api/market/purchases', $this->buyer, ['listings' => [$word, $excel], 'coupon' => 'RENTREE20']))['data']['id'];
        self::assertSame(1_505_000, $this->requestsTo('/transaction/initialize')[0]['body']['amount']);
        $this->transaction("buy-$id", 'success', 1_505_000, ['fees' => 0]);
        self::assertSame(200, $this->webhook($this->chargeSuccess("buy-$id"))->getStatusCode());
        $lines = $this->connection()->fetchAllAssociative('SELECT price, list_price, commission, coupon_id IS NOT NULL AS coupon FROM purchase_item ORDER BY list_price DESC');
        self::assertSame([[10050, 15000, 2010, 1], [5000, 5000, 1000, 0]], array_map(static fn(array $l): array => array_map('intval', array_values($l)), $lines));
        self::assertSame([1, false], [$this->json($this->request('GET', $coupons, $this->c->creator))['data'][0]['uses'], $this->json($this->request('GET', $coupons, $this->c->creator))['data'][0]['valid']]);

        // Its uses gone: refused to the next buyer, who pays the full price without it.
        $next = $this->buyer('suivant@exemple.test');
        $this->em()->flush();
        $refused = $this->request('POST', '/api/market/purchases', $next, ['listings' => [$word], 'coupon' => 'RENTREE20']);
        self::assertSame([422, 'invalid_purchase'], [$refused->getStatusCode(), $this->json($refused)['code'] ?? null]);
        self::assertSame(201, $this->request('POST', '/api/market/purchases', $next, ['listings' => [$word]])->getStatusCode());

        // Deleted: the purchase keeps what it paid.
        $this->request('DELETE', "$coupons/" . $this->json($this->request('GET', $coupons, $this->c->creator))['data'][0]['id'], $this->c->creator);
        self::assertSame([], $this->json($this->request('GET', $coupons, $this->c->creator))['data']);
        self::assertSame([10050, 0], array_map('intval', array_values($this->connection()->fetchAssociative('SELECT MIN(price), COUNT(coupon_id) FROM purchase_item WHERE list_price = 15000'))));
    }

    public function testPastItsLastDayItNoLongerApplies(): void
    {
        [$course, $word] = $this->onSale($this->c, 'Insérer un tableau', 15000);
        $coupons = "/api/workspaces/{$this->c->id()}/courses/$course/listing/coupons";
        $this->request('POST', $coupons, $this->c->creator, ['code' => 'FLASH', 'percent' => 50, 'ends_on' => date('Y-m-d')]);
        self::assertSame(7500, $this->json($this->request('GET', "/api/market/cards?ids=$word&coupon=FLASH", null))['data'][0]['price']);
        $this->connection()->executeStatement('UPDATE listing_coupon SET ends_at = ?', [time() - 1]);
        self::assertSame(422, $this->request('GET', "/api/market/cards?ids=$word&coupon=FLASH", null)->getStatusCode());
        self::assertFalse($this->json($this->request('GET', $coupons, $this->c->creator))['data'][0]['valid']);
    }

    private function buyer(string $email): UserEntity
    {
        $buyer = new UserEntity(new Email($email), new FirstName('Awa'), new LastName('Diop'), AccountOrigin::BUYER);
        $this->em()->persist($buyer);

        return $buyer;
    }

    /** @return array{0: string, 1: string} a course of two text lessons put online at this price, and its sheet */
    private function onSale(Company $company, string $title, int $price): array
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

        return [$course['id'], $sheet];
    }
}
