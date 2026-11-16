<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Learning\Application\Purchases;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AccountOrigin;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;

/**
 * Buying on the market place (lot 6, palier 6, PR 3), against the fake Paystack: a buyer's account with no
 * company; « Buy now » for courses of two companies at once, in CFA francs; the payment read from Paystack, never
 * from the URL, and applied once by the way back or the webhook; the fees shared in proportion to the prices and
 * the commission kept on each line; what cannot be bought is refused.
 */
final class PurchasePaymentTest extends PaystackTestCase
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
        $this->buyer->verifyEmail($this->buyer->getEmailVerificationToken());
        $this->em()->persist($this->buyer);
        $this->em()->flush();
    }

    public function testABuyerSignsUpWithNoCompany(): void
    {
        $answer = $this->request('POST', '/api/auth/signup', null, ['first_name' => 'Fatou', 'last_name' => 'Sow', 'email' => 'fatou@exemple.test', 'password' => 'Un-mot-de-passe-long-1', 'buyer' => true]);
        self::assertContains($answer->getStatusCode(), [200, 201], (string) $answer->getBody());
        $user = $this->connection()->fetchAssociative("SELECT id, account_origin FROM user WHERE email = 'fatou@exemple.test'");
        self::assertSame('buyer', $user['account_origin']);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM workspace WHERE owner_id = ?', [$user['id']]), 'no company is made');

        // Its space is in the shop window; the screens of a company are not for it.
        $buyer = $this->em()->find(UserEntity::class, new \Shared\Domain\ValueObjects\Id(\Ramsey\Uuid\Uuid::fromBytes($user['id'])->toString()));
        $app = $this->request('GET', '/app', $buyer);
        self::assertSame([302, '/formations/mes-achats'], [$app->getStatusCode(), $app->getHeaderLine('Location')]);
        self::assertSame(200, $this->request('GET', '/formations/mes-achats', $buyer)->getStatusCode());
        self::assertSame([], $this->json($this->request('GET', '/api/market/purchases', $buyer))['data']);
    }

    public function testTwoCoursesOfTwoCompaniesPaidAtOnce(): void
    {
        $first = $this->onSale($this->c, 'Insérer un tableau', 15000);
        $other = $this->company('autre');
        $second = $this->onSale($other, 'Facturer un client', 5000);

        $started = $this->request('POST', '/api/market/purchases', $this->buyer, ['listings' => [$first, $second]]);
        self::assertSame(201, $started->getStatusCode(), (string) $started->getBody());
        $id = $this->json($started)['data']['id'];
        $reference = "buy-$id";
        $asked = $this->requestsTo('/transaction/initialize')[0]['body'];
        self::assertSame([2_000_000, 'XOF', 'acheteur@exemple.test', $reference], [$asked['amount'], $asked['currency'], $asked['email'], $asked['reference']], 'in subunits of XOF');
        self::assertStringEndsWith("/purchase-callback/$id", $asked['callback_url']);

        // Back from Paystack before it knows: nothing opens.
        $back = $this->request('GET', "/purchase-callback/$id", $this->buyer);
        self::assertSame('/formations/mes-achats?payment=pending', $back->getHeaderLine('Location'));
        self::assertSame([], $this->json($this->request('GET', '/api/market/purchases', $this->buyer))['data']);

        // Paid with 700 F of fees: shared 525 and 175, the commission 20 % while none is set.
        $this->transaction($reference, 'success', 2_000_000, ['fees' => 70_000]);
        self::assertSame(200, $this->webhook($this->chargeSuccess($reference))->getStatusCode());
        self::assertSame(200, $this->webhook($this->chargeSuccess($reference) . ' ')->getStatusCode(), 'applied once');
        $lines = $this->connection()->fetchAllAssociative('SELECT title, price, commission, fee_share FROM purchase_item ORDER BY price DESC');
        self::assertSame([['Insérer un tableau', 15000, 3000, 525], ['Facturer un client', 5000, 1000, 175]], array_map(static fn(array $l): array => [$l['title'], (int) $l['price'], (int) $l['commission'], (int) $l['fee_share']], $lines));
        self::assertSame(['paid', 700, 'card'], array_values($this->connection()->fetchAssociative('SELECT status, fees, channel FROM purchase')));
        self::assertSame('/formations/mes-achats?payment=paid', $this->request('GET', "/purchase-callback/$id", $this->buyer)->getHeaderLine('Location'));
        self::assertSame(['Insérer un tableau', 'Facturer un client'], array_column($this->json($this->request('GET', '/api/market/purchases', $this->buyer))['data'], 'title'));

        // Bought: not again.
        $again = $this->request('POST', '/api/market/purchases', $this->buyer, ['listings' => [$first]]);
        self::assertSame([422, 'invalid_purchase'], [$again->getStatusCode(), $this->json($again)['code'] ?? null]);
    }

    public function testAPaymentThatIsNotTheOneDueOpensNothing(): void
    {
        $listing = $this->onSale($this->c, 'Insérer un tableau', 15000);
        $failed = $this->json($this->request('POST', '/api/market/purchases', $this->buyer, ['listings' => [$listing]]))['data']['id'];
        $this->transaction("buy-$failed", 'failed', 1_500_000);
        self::assertSame('/formations/mes-achats?payment=failed', $this->request('GET', "/purchase-callback/$failed", $this->buyer)->getHeaderLine('Location'));

        // Paid less than due: refused, Paystack retries, nothing opens.
        $short = $this->json($this->request('POST', '/api/market/purchases', $this->buyer, ['listings' => [$listing]]))['data']['id'];
        $this->transaction("buy-$short", 'success', 100);
        self::assertSame(400, $this->webhook($this->chargeSuccess("buy-$short"))->getStatusCode());
        self::assertSame(['failed', 'pending'], $this->connection()->fetchFirstColumn('SELECT status FROM purchase ORDER BY id'));
        self::assertSame([], $this->json($this->request('GET', '/api/market/purchases', $this->buyer))['data']);
    }

    public function testWhatCannotBeBought(): void
    {
        $listing = $this->onSale($this->c, 'Insérer un tableau', 15000);
        self::assertSame(401, $this->request('POST', '/api/market/purchases', null, ['listings' => [$listing]])->getStatusCode(), 'signed in first');
        foreach (['nothing' => [], 'not a list' => 'x', 'an unknown sheet' => [$this->c->id()]] as $case => $listings) {
            self::assertSame(422, $this->request('POST', '/api/market/purchases', $this->buyer, ['listings' => $listings])->getStatusCode(), $case);
        }
        self::assertSame(422, $this->request('POST', '/api/market/purchases', $this->c->learner, ['listings' => [$listing]])->getStatusCode(), 'a course of one\'s own company');
        $this->request('POST', "/admin/api/market/listings/$listing/withdraw", $this->root, ['reason' => 'Retirée.']);
        self::assertSame(422, $this->request('POST', '/api/market/purchases', $this->buyer, ['listings' => [$listing]])->getStatusCode(), 'withdrawn');
        self::assertSame([], $this->requestsTo('/transaction/initialize'));
        // The shares of the fees add up to them, the rounding on the last line.
        self::assertSame([[2, 2, 2], [0, 1], [33, 66]], [Purchases::shares(6, [1, 1, 1]), Purchases::shares(1, [1, 1]), Purchases::shares(99, [1, 2])]);
    }

    /** A course of one text lesson, published and put online at this price; its sheet. */
    private function onSale(Company $company, string $title, int $price): string
    {
        $base = "/api/workspaces/{$company->id()}";
        $course = $this->json($this->request('POST', "$base/courses", $company->creator, ['title' => $title]))['data'];
        $path = "$base/courses/{$course['id']}";
        $this->request('POST', "$path/sections/{$course['sections'][0]['id']}/lessons", $company->creator, ['type' => 'text', 'title' => 'Lire', 'body' => 'Le texte.']);
        $this->request('POST', "$path/sections/{$course['sections'][0]['id']}/lessons", $company->creator, ['type' => 'text', 'title' => 'Relire', 'body' => 'Encore.']);
        self::assertSame(200, $this->request('PATCH', $path, $company->creator, ['status' => 'published'])->getStatusCode());
        $this->request('POST', '/admin/api/market/categories', $this->root, ['name' => 'Bureautique']);
        $category = array_column($this->json($this->request('GET', '/admin/api/market/categories', $this->root))['data'], 'id', 'name')['Bureautique'];
        $this->request('PUT', "$path/listing", $company->creator, ['price' => $price, 'category' => $category, 'pitch' => 'Apprendre.']);
        $sheet = $this->json($this->request('POST', "$path/listing/submit", $company->owner))['data']['id'];
        self::assertSame(200, $this->request('POST', "/admin/api/market/listings/$sheet/approve", $this->root, [])->getStatusCode());

        return $sheet;
    }
}
