<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Learning\Application\Payouts;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AccountOrigin;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;

/**
 * The revenues and the payouts of the market place (lot 6, palier 6, PR 5): each sale brings its company the price
 * less the commission and its share of the Paystack fees; the account is given by the owner alone and checked by
 * Paystack, the platform keeping its last four digits; once the refund delay is past, what is due leaves by Paystack
 * Transfers, once a period; a refund asked or granted holds a sale back; a failed transfer is sent again by the
 * super-admin. A company sees its own sales only.
 */
final class PayoutsTest extends PaystackTestCase
{
    private Company $c;
    private UserEntity $root;
    private UserEntity $buyer;
    private Payouts $payouts;
    private string $sales;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->company('vendeur');
        $this->root = $this->user('root@platform.test');
        $this->root->setRole(Role::ADMIN);
        $this->buyer = new UserEntity(new Email('acheteur@exemple.test'), new FirstName('Awa'), new LastName('Diop'), AccountOrigin::BUYER);
        $this->em()->persist($this->buyer);
        $this->em()->flush();
        $this->payouts = $this->payouts();
        $this->sales = "/api/workspaces/{$this->c->id()}/sales";
    }

    public function testTheSalesTheirNetAndWhoSeesThem(): void
    {
        [, $word] = $this->onSale('Insérer un tableau', 15000);
        [, $excel] = $this->onSale('Filtrer un tableau', 5000);
        $this->bought([$word, $excel], 2_000_000, 70_000);

        $data = $this->json($this->request('GET', $this->sales, $this->c->owner))['data'];
        self::assertSame([['Filtrer un tableau', 5000, 1000, 175, 3825, 'waiting', 'Awa D.'], ['Insérer un tableau', 15000, 3000, 525, 11475, 'waiting', 'Awa D.']], array_map(static fn(array $s): array => [$s['title'], $s['price'], $s['commission'], $s['fees'], $s['net'], $s['state'], $s['buyer']], $data['sales']));
        self::assertSame([20000, 4000, 700, 15300, 15300, 0, 'month', 14], [$data['summary']['sold'], $data['summary']['commission'], $data['summary']['fees'], $data['summary']['net'], $data['summary']['waiting'], $data['summary']['due'], $data['summary']['every'], $data['summary']['refund_days']]);
        self::assertSame([null, true], [$data['account'], $data['may_edit_account']]);
        self::assertFalse($this->json($this->request('GET', $this->sales, $this->c->admin))['data']['may_edit_account']);

        // Not the creator, not a learner; another company sees nothing of them.
        foreach ([$this->c->creator, $this->c->learner] as $who) {
            self::assertSame(403, $this->request('GET', $this->sales, $who)->getStatusCode());
        }
        $other = $this->company('autre');
        self::assertSame(404, $this->request('GET', $this->sales, $other->owner)->getStatusCode());
        self::assertSame([], $this->json($this->request('GET', "/api/workspaces/{$other->id()}/sales", $other->owner))['data']['sales']);
    }

    public function testTheAccountIsTheOwnersAndCheckedByPaystack(): void
    {
        $account = "/api/workspaces/{$this->c->id()}/payout-account";
        self::assertSame(403, $this->request('GET', "$account/banks", $this->c->admin)->getStatusCode());
        self::assertSame(403, $this->request('PUT', $account, $this->c->admin, ['bank_code' => 'CI034', 'account_number' => '0123456789', 'holder' => 'Moi'])->getStatusCode());
        $banks = $this->json($this->request('GET', "$account/banks", $this->c->owner))['data'];
        self::assertSame([['CI034', 'bank'], ['ORANGE_CI', 'mobile_money']], array_map(static fn(array $b): array => [$b['code'], $b['kind']], $banks));

        foreach (['no holder' => ['bank_code' => 'CI034', 'account_number' => '0123456789', 'holder' => ' '], 'a number too short' => ['bank_code' => 'CI034', 'account_number' => '12', 'holder' => 'Société'], 'a bank not listed' => ['bank_code' => 'XX', 'account_number' => '0123456789', 'holder' => 'Société'], 'refused by Paystack' => ['bank_code' => 'CI034', 'account_number' => 'CI93ABCDEF', 'holder' => 'Société']] as $case => $body) {
            $answer = $this->request('PUT', $account, $this->c->owner, $body);
            self::assertSame([422, 'invalid_payout_account'], [$answer->getStatusCode(), $this->json($answer)['code'] ?? null], $case);
        }
        $saved = $this->json($this->request('PUT', $account, $this->c->owner, ['bank_code' => 'ORANGE_CI', 'account_number' => '07 07 12 34 56', 'holder' => 'Société Vendeur']))['data'];
        self::assertSame(['mobile_money', 'ORANGE CIV', 'Société Vendeur', '3456'], [$saved['kind'], $saved['bank_name'], $saved['holder'], $saved['last4']]);
        $made = array_slice($this->requestsTo('/transferrecipient'), -1)[0]['body'];
        self::assertSame(['mobile_money', '0707123456', 'XOF'], [$made['type'], $made['account_number'], $made['currency']]);
        self::assertStringNotContainsString('0707123456', (string) json_encode($this->connection()->fetchAllAssociative('SELECT * FROM payout_account')), 'the whole number stays at Paystack');
    }

    public function testWhatIsDueLeavesOncePastTheDelayOnceAPeriod(): void
    {
        [$course, $word] = $this->onSale('Insérer un tableau', 15000);
        [$other, $excel] = $this->onSale('Filtrer un tableau', 5000);
        [, $outlook] = $this->onSale('Classer ses e-mails', 3000);
        $this->bought([$word, $excel, $outlook], 2_300_000, 0);

        // No account yet, within the delay: nothing leaves.
        self::assertSame(0, $this->payouts->run());
        $this->request('PUT', "/api/workspaces/{$this->c->id()}/payout-account", $this->c->owner, ['bank_code' => 'CI034', 'account_number' => '0123456789', 'holder' => 'Société Vendeur']);
        self::assertSame(0, $this->payouts->run(), 'within the refund delay');

        // A refund asked holds one sale back, one refused leaves another payable; past 14 days, the rest leaves.
        $this->request('POST', '/api/market/purchases/refunds', $this->buyer, ['course_id' => $course, 'reason' => 'Erreur.']);
        $this->request('POST', '/api/market/purchases/refunds', $this->buyer, ['course_id' => $other, 'reason' => 'Erreur.']);
        $asked = $this->json($this->request('GET', '/admin/api/market/refunds', $this->root))['data']['requested'];
        $this->request('POST', "/admin/api/market/refunds/{$asked[1]['id']}/refuse", $this->root, ['reason' => 'Non.']);
        $this->connection()->executeStatement('UPDATE purchase SET paid_at = ?', [time() - 15 * 86400]);
        self::assertSame(1, $this->payouts->run());
        self::assertSame(0, $this->payouts->run(), 'once a period');
        $transfer = $this->transfers()[0];
        self::assertSame([(4000 + 2400) * 100, 'XOF', 'balance'], [$transfer['amount'], $transfer['currency'], $transfer['source']], 'the two sales net of 20 %');
        self::assertStringStartsWith('pay-', $transfer['reference']);

        // Paystack says it is done: the company sees it paid.
        $this->webhook((string) json_encode(['event' => 'transfer.success', 'data' => ['reference' => $transfer['reference']]]));
        $data = $this->json($this->request('GET', $this->sales, $this->c->owner))['data'];
        self::assertSame([['success', 6400, 'Banque Atlantique Côte d\'Ivoire ••••6789']], array_map(static fn(array $p): array => [$p['status'], $p['amount'], $p['recipient']], $data['payouts']));
        self::assertSame([6400, 0, 12000], [$data['summary']['paid'], $data['summary']['due'], $data['summary']['waiting']], 'the sale whose refund is asked waits');
        self::assertSame(['Classer ses e-mails' => 'in_payout', 'Filtrer un tableau' => 'in_payout', 'Insérer un tableau' => 'waiting'], array_column($data['sales'], 'state', 'title'));
    }

    public function testAFailedTransferIsSentAgainByTheSuperAdmin(): void
    {
        [, $word] = $this->onSale('Insérer un tableau', 15000);
        $this->bought([$word], 1_500_000, 0);
        $this->request('PUT', "/api/workspaces/{$this->c->id()}/payout-account", $this->c->owner, ['bank_code' => 'CI034', 'account_number' => '0123456789', 'holder' => 'Société Vendeur']);
        $this->connection()->executeStatement('UPDATE purchase SET paid_at = ?', [time() - 15 * 86400]);

        // Refused by Paystack (its balance is short): failed, said to the super-admin.
        self::assertSame(401, $this->request('GET', '/admin/api/market/payouts', $this->c->owner)->getStatusCode());
        $this->setWorld(['transfer_refused' => 'Your balance is not enough to fulfil this request']);
        $list = $this->json($this->request('POST', '/admin/api/market/payouts/run', $this->root, []))['data'];
        self::assertSame([['failed', 12000, 'Your balance is not enough to fulfil this request', 'Societe vendeur']], array_map(static fn(array $p): array => [$p['status'], $p['amount'], $p['failure'], $p['company']], $list));

        // Sent again under a new reference; then Paystack fails it later: failed again, with its reason.
        $this->setWorld(['transfer_refused' => null]);
        $list = $this->json($this->request('POST', "/admin/api/market/payouts/{$list[0]['id']}/retry", $this->root, []))['data'];
        self::assertSame(['sent', 2], [$list[0]['status'], $list[0]['attempts']]);
        $reference = $this->transfers()[1]['reference'];
        self::assertStringEndsWith('-2', $reference);
        $this->webhook((string) json_encode(['event' => 'transfer.failed', 'data' => ['reference' => $reference, 'reason' => 'Account closed']]));
        self::assertSame(['failed', 'Account closed'], [$this->json($this->request('GET', '/admin/api/market/payouts', $this->root))['data'][0]['status'], $this->json($this->request('GET', '/admin/api/market/payouts', $this->root))['data'][0]['failure']]);
        self::assertSame(422, $this->request('POST', '/admin/api/market/payouts/' . $this->c->id() . '/retry', $this->root, [])->getStatusCode());

        // A transfer waiting for a code by SMS is no payout: the super-admin is told to turn it off.
        $this->setWorld(['transfer_status' => 'otp']);
        $this->json($this->request('POST', "/admin/api/market/payouts/{$list[0]['id']}/retry", $this->root, []));
        self::assertStringContainsString('OTP', (string) $this->json($this->request('GET', '/admin/api/market/payouts', $this->root))['data'][0]['failure']);
    }

    /** @return list<array<string,mixed>> what was asked of Paystack's transfers, not of its recipients */
    private function transfers(): array
    {
        return array_values(array_map(static fn(array $r): array => $r['body'], array_filter($this->requestsTo('/transfer'), static fn(array $r): bool => $r['path'] === '/transfer')));
    }

    /** @param list<string> $listings bought and paid at once by the buyer, for this amount and these fees in subunits */
    private function bought(array $listings, int $amount, int $fees): void
    {
        $id = $this->json($this->request('POST', '/api/market/purchases', $this->buyer, ['listings' => $listings]))['data']['id'];
        $this->transaction("buy-$id", 'success', $amount, ['fees' => $fees]);
        self::assertSame(200, $this->webhook($this->chargeSuccess("buy-$id"))->getStatusCode());
    }

    /** @return array{0: string, 1: string} a course of two text lessons put online at this price, and its sheet */
    private function onSale(string $title, int $price): array
    {
        $base = "/api/workspaces/{$this->c->id()}";
        $course = $this->json($this->request('POST', "$base/courses", $this->c->creator, ['title' => $title]))['data'];
        $path = "$base/courses/{$course['id']}";
        foreach (['Lire', 'Relire'] as $lesson) {
            $this->request('POST', "$path/sections/{$course['sections'][0]['id']}/lessons", $this->c->creator, ['type' => 'text', 'title' => $lesson, 'body' => 'Le texte.']);
        }
        self::assertSame(200, $this->request('PATCH', $path, $this->c->creator, ['status' => 'published'])->getStatusCode());
        $this->request('POST', '/admin/api/market/categories', $this->root, ['name' => 'Bureautique']);
        $category = array_column($this->json($this->request('GET', '/admin/api/market/categories', $this->root))['data'], 'id', 'name')['Bureautique'];
        $this->request('PUT', "$path/listing", $this->c->creator, ['price' => $price, 'category' => $category, 'pitch' => 'Apprendre.']);
        $sheet = $this->json($this->request('POST', "$path/listing/submit", $this->c->owner))['data']['id'];
        self::assertSame(200, $this->request('POST', "/admin/api/market/listings/$sheet/approve", $this->root, [])->getStatusCode());

        return [$course['id'], $sheet];
    }
}
