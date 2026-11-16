<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Support\RecordingTransport;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AccountOrigin;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;

/**
 * The refunds of the market place (decided on 16/11): asked by the buyer with a reason, within the delay and while
 * less than half of the course is finished; granted by the super-admin, Paystack refunding the line, the course
 * closing and its certificate revoked; or refused with a reason. The buyer is told by e-mail and in My purchases.
 * Only the super-admin decides.
 */
final class RefundsTest extends PaystackTestCase
{
    private Company $c;
    private UserEntity $root;
    private UserEntity $buyer;
    private RecordingTransport $mails;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->company('vendeur');
        $this->root = $this->user('root@platform.test');
        $this->root->setRole(Role::ADMIN);
        $this->buyer = new UserEntity(new Email('acheteur@exemple.test'), new FirstName('Awa'), new LastName('Diop'), AccountOrigin::BUYER);
        $this->em()->persist($this->buyer);
        $this->em()->flush();
        $this->mails = $this->service(TransportInterface::class);
        $this->mails->failing = false;
        $this->refunds();
    }

    public function testAskedThenGrantedThePaymentRefundedAndTheCourseClosed(): void
    {
        [$course, $listing] = $this->onSale('Insérer un tableau', 15000);
        $this->bought([$listing], 1_500_000);
        $catalogue = "/api/workspaces/{$this->c->id()}/catalogue/$course";
        self::assertSame(200, $this->request('GET', $catalogue, $this->buyer)->getStatusCode());
        $mine = $this->json($this->request('GET', '/api/market/purchases', $this->buyer))['data'][0];
        self::assertSame([true, null], [$mine['refundable'], $mine['refund']]);
        self::assertSame($mine['paid_at'] + 14 * 86400, $mine['refund_until'], '14 days while the super-admin has set none');

        // Asked, with a reason; once.
        self::assertSame(422, $this->request('POST', '/api/market/purchases/refunds', $this->buyer, ['course_id' => $course, 'reason' => ' '])->getStatusCode());
        $asked = $this->json($this->request('POST', '/api/market/purchases/refunds', $this->buyer, ['course_id' => $course, 'reason' => 'Ce n’est pas la bonne version de Word.']))['data'][0];
        self::assertSame([['status' => 'requested', 'refusal' => null], false], [$asked['refund'], $asked['refundable']]);
        self::assertSame(422, $this->request('POST', '/api/market/purchases/refunds', $this->buyer, ['course_id' => $course, 'reason' => 'Encore.'])->getStatusCode(), 'asked already');
        self::assertSame(200, $this->request('GET', $catalogue, $this->buyer)->getStatusCode(), 'asked only: still open');

        // Only the super-admin decides; Paystack refunds the line.
        self::assertSame(401, $this->request('GET', '/admin/api/market/refunds', $this->c->owner)->getStatusCode());
        $queue = $this->json($this->request('GET', '/admin/api/market/refunds', $this->root))['data'];
        self::assertSame([['Insérer un tableau', 15000, 'Awa Diop', 'Ce n’est pas la bonne version de Word.', 0]], array_map(static fn(array $r): array => [$r['title'], $r['price'], $r['buyer'], $r['reason'], $r['finished']], $queue['requested']));
        $sent = count($this->mails->sent);
        $this->request('POST', "/admin/api/market/refunds/{$queue['requested'][0]['id']}/grant", $this->root, []);
        $refund = $this->requestsTo('/refund')[0]['body'];
        self::assertSame([1_500_000, 'XOF'], [$refund['amount'], $refund['currency']]);
        self::assertStringStartsWith('buy-', $refund['transaction']);

        // The course closes; the buyer is told; it may be bought again.
        self::assertSame(404, $this->request('GET', $catalogue, $this->buyer)->getStatusCode());
        self::assertSame('sent', $this->json($this->request('GET', '/api/market/purchases', $this->buyer))['data'][0]['refund']['status']);
        self::assertCount($sent + 1, $this->mails->sent);
        $mail = $this->mails->sent[$sent]->getOriginalMessage();
        self::assertSame(['Remboursement accordé : Insérer un tableau', 'acheteur@exemple.test'], [$mail->getSubject(), $mail->getTo()[0]->getAddress()]);
        self::assertSame(422, $this->request('POST', "/admin/api/market/refunds/{$queue['requested'][0]['id']}/grant", $this->root, [])->getStatusCode(), 'decided already');
        self::assertFalse($this->json($this->request('GET', "/api/market/courses/$listing", $this->buyer))['data']['bought']);

        // Paystack says it is done.
        $this->webhook((string) json_encode(['event' => 'refund.processed', 'data' => ['id' => 3018284, 'status' => 'processed']]));
        self::assertSame('processed', $this->json($this->request('GET', '/api/market/purchases', $this->buyer))['data'][0]['refund']['status']);
    }

    public function testRefusedWithAReasonOrNotAskedPastTheRules(): void
    {
        [$course, $listing] = $this->onSale('Insérer un tableau', 15000);
        $this->bought([$listing], 1_500_000);
        $this->request('POST', '/api/market/purchases/refunds', $this->buyer, ['course_id' => $course, 'reason' => 'Trop cher.']);
        $id = $this->json($this->request('GET', '/admin/api/market/refunds', $this->root))['data']['requested'][0]['id'];
        self::assertSame(422, $this->request('POST', "/admin/api/market/refunds/$id/refuse", $this->root, [])->getStatusCode(), 'a reason is asked');
        $sent = count($this->mails->sent);
        $this->request('POST', "/admin/api/market/refunds/$id/refuse", $this->root, ['reason' => 'Le prix était affiché avant l’achat.']);
        $mine = $this->json($this->request('GET', '/api/market/purchases', $this->buyer))['data'][0];
        self::assertSame([['status' => 'refused', 'refusal' => 'Le prix était affiché avant l’achat.'], false], [$mine['refund'], $mine['refundable']]);
        self::assertSame('Remboursement refusé : Insérer un tableau', $this->mails->sent[$sent]->getOriginalMessage()->getSubject());
        self::assertSame(200, $this->request('GET', "/api/workspaces/{$this->c->id()}/catalogue/$course", $this->buyer)->getStatusCode(), 'refused: still open');
        self::assertSame([], $this->requestsTo('/refund'));

        // Half of another course followed: no refund; past the delay: neither.
        [$other, $otherListing] = $this->onSale('Filtrer un tableau', 5000);
        $this->bought([$otherListing], 500_000);
        $catalogue = "/api/workspaces/{$this->c->id()}/catalogue/$other";
        $this->request('POST', "$catalogue/enrollment", $this->buyer);
        $lesson = $this->json($this->request('GET', $catalogue, $this->buyer))['data']['sections'][0]['lessons'][0]['id'];
        $this->request('PUT', "$catalogue/lessons/$lesson/progress", $this->buyer, ['completed' => true]);
        $half = $this->request('POST', '/api/market/purchases/refunds', $this->buyer, ['course_id' => $other, 'reason' => 'Pas pour moi.']);
        self::assertSame([422, 'invalid_refund'], [$half->getStatusCode(), $this->json($half)['code'] ?? null]);
        $this->connection()->executeStatement('DELETE FROM lesson_progress');
        $this->connection()->executeStatement('UPDATE purchase SET paid_at = ?', [time() - 15 * 86400]);
        self::assertSame(422, $this->request('POST', '/api/market/purchases/refunds', $this->buyer, ['course_id' => $other, 'reason' => 'Pas pour moi.'])->getStatusCode(), 'past 14 days');
        self::assertSame(422, $this->request('POST', '/api/market/purchases/refunds', $this->c->learner, ['course_id' => $other, 'reason' => 'Moi ?'])->getStatusCode(), 'not a purchase of theirs');
    }

    public function testTheCertificateIsRevokedAndPaystackRefusingChangesNothing(): void
    {
        [$course, $listing] = $this->onSale('Insérer un tableau', 15000);
        $this->bought([$listing], 1_500_000);
        $this->request('POST', '/api/market/purchases/refunds', $this->buyer, ['course_id' => $course, 'reason' => 'Erreur.']);
        // A certificate already delivered, as if finished after asking.
        $this->connection()->insert('certificate', [
            'id' => \Ramsey\Uuid\Uuid::uuid7()->getBytes(), 'workspace_id' => $this->c->workspace->getId()->getValue()->getBytes(),
            'user_id' => $this->buyer->getId()->getValue()->getBytes(), 'item_kind' => 'course', 'item_id' => \Ramsey\Uuid\Uuid::fromString($course)->getBytes(),
            'code' => 'AAAA-BBBB-CCCC', 'name' => 'Awa Diop', 'title' => 'Insérer un tableau', 'completed_on' => date('Y-m-d'), 'issued_at' => time(),
            'template' => '{}', 'pdf' => 'pending', 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $id = $this->json($this->request('GET', '/admin/api/market/refunds', $this->root))['data']['requested'][0]['id'];

        $this->setWorld(['refuse_refund' => true]);
        $failed = $this->request('POST', "/admin/api/market/refunds/$id/grant", $this->root, []);
        self::assertSame([502, 'payment_gateway_error'], [$failed->getStatusCode(), $this->json($failed)['code'] ?? null]);
        self::assertSame('requested', $this->json($this->request('GET', '/api/market/purchases', $this->buyer))['data'][0]['refund']['status']);
        self::assertNull($this->connection()->fetchOne('SELECT revoked_at FROM certificate'));

        $this->setWorld(['refuse_refund' => false]);
        $this->request('POST', "/admin/api/market/refunds/$id/grant", $this->root, []);
        self::assertSame('Formation remboursée.', $this->connection()->fetchOne('SELECT revoked_reason FROM certificate'));
        self::assertStringContainsString('Attestation révoquée', (string) $this->request('GET', '/verifier/AAAA-BBBB-CCCC', null)->getBody());
    }

    /** @param list<string> $listings bought and paid at once by the buyer, for this amount in subunits */
    private function bought(array $listings, int $amount): void
    {
        $id = $this->json($this->request('POST', '/api/market/purchases', $this->buyer, ['listings' => $listings]))['data']['id'];
        $this->transaction("buy-$id", 'success', $amount);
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
