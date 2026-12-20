<?php

declare(strict_types=1);

namespace Learning\Application;

use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Paystack\Paystack;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Presentation\Security\CanonicalPublicUrl;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;

/**
 * The purchases of the market place (lot 6, palier 6, PR 3). A buyer pays the courses on sale at once through
 * Paystack, under the reference buy-{id}; the payment is read from Paystack, never from what comes back in a URL,
 * and applied once. Each line keeps its price, the commission of the platform and its share of the Paystack fees,
 * shared in proportion to the prices. A course paid opens to its buyer, and only it: see PurchaseAccess.
 */
class Purchases
{
    public const PENDING = 'pending';
    public const PAID = 'paid';
    public const FAILED = 'failed';

    /** The commission while the super-admin has set none: the rate shown under Settings, Billing. */
    private const COMMISSION_DEFAULT = 20;

    public function __construct(
        private Connection $db,
        private Paystack $paystack,
        private CanonicalPublicUrl $urls,
        private Coupons $coupons,
        #[Inject('option.market.commission_percent')]
        private mixed $commission = null,
    ) {
    }

    /**
     * A purchase of these courses on sale, and the page of Paystack where it is paid.
     *
     * @param mixed $listings the sheets of sale, by id
     * @return array{id: string, url: string}
     * @throws InvalidArgumentException when a course cannot be bought by this person
     * @throws PaymentException when Paystack does not start the payment
     */
    public function start(UserEntity $buyer, mixed $listings, mixed $coupon = null): array
    {
        $ids = is_array($listings) ? array_values(array_unique(array_filter($listings, static fn(mixed $id): bool => is_string($id) && Uuid::isValid($id)))) : [];
        if ($ids === [] || count($ids) !== count($listings) || count($ids) > 20) {
            throw new InvalidArgumentException('Choose the courses to buy.');
        }
        $rows = $this->db->fetchAllAssociative(
            "SELECT l.id, l.workspace_id, l.course_id, l.price, c.title FROM listing l
             JOIN course c ON c.id = l.course_id AND c.status = 'published'
             WHERE l.status = 'live' AND l.id IN (?)",
            [array_map(static fn(string $id): string => Uuid::fromString($id)->getBytes(), $ids)],
            [ArrayParameterType::BINARY],
        );
        if (count($rows) !== count($ids)) {
            throw new InvalidArgumentException('A course is no longer on sale.');
        }
        $me = $buyer->getId()->getValue()->getBytes();
        foreach ($rows as $row) {
            if ($this->owns($me, $row['course_id'])) {
                throw new InvalidArgumentException('This course is bought already: it is in My purchases.');
            }
            if ($this->isMember($me, $row['workspace_id'])) {
                throw new InvalidArgumentException('This course is one of your company: follow it from its catalogue.');
            }
        }
        $email = $buyer->getEmail()?->value ?? throw new InvalidArgumentException('Your account has no e-mail address.');

        $id = Uuid::uuid7();
        $reference = 'buy-' . $id->toString();
        $now = time();
        // A coupon, typed in the basket, lowers what is paid (PR 6).
        $prices = [];
        foreach ($rows as $row) {
            $prices[Uuid::fromBytes($row['id'])->toString()] = (int) $row['price'];
        }
        $priced = $this->coupons->apply($prices, $coupon);
        $total = array_sum(array_column($priced, 'price'));
        $this->db->transactional(function () use ($id, $me, $reference, $total, $now, $rows, $priced): void {
            $this->db->insert('purchase', [
                'id' => $id->getBytes(), 'user_id' => $me, 'reference' => $reference, 'status' => self::PENDING, 'total' => $total, 'created_at' => $now,
            ], ['id' => ParameterType::BINARY, 'user_id' => ParameterType::BINARY]);
            foreach ($rows as $row) {
                $line = $priced[Uuid::fromBytes($row['id'])->toString()];
                $this->db->insert('purchase_item', [
                    'id' => Uuid::uuid7()->getBytes(), 'purchase_id' => $id->getBytes(), 'workspace_id' => $row['workspace_id'],
                    'course_id' => $row['course_id'], 'listing_id' => $row['id'], 'title' => $row['title'], 'price' => $line['price'],
                    'list_price' => $line['list_price'], 'coupon_id' => $line['coupon'] === null ? null : Uuid::fromString($line['coupon'])->getBytes(), 'created_at' => $now,
                ], ['id' => ParameterType::BINARY, 'purchase_id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'course_id' => ParameterType::BINARY, 'listing_id' => ParameterType::BINARY, 'coupon_id' => ParameterType::BINARY]);
            }
        });

        return [
            'id' => $id->toString(),
            'url' => $this->paystack->startTransaction($reference, $email, $total, $this->urls->forPath('/purchase-callback/' . $id->toString())),
        ];
    }

    /**
     * Read from Paystack and applied once: paid, the fees shared and the commission kept on each line; failed,
     * nothing opens. A payment Paystack does not know yet changes nothing.
     *
     * @throws PaymentException when Paystack says nothing either way: the webhook retries
     */
    public function settle(string $id): ?string
    {
        $row = Uuid::isValid($id) ? $this->db->fetchAssociative('SELECT * FROM purchase WHERE id = ?', [Uuid::fromString($id)->getBytes()], [ParameterType::BINARY]) : false;
        if ($row === false) {
            return null;
        }
        if ($row['status'] !== self::PENDING) {
            return $row['status'];
        }
        $transaction = $this->paystack->verify($row['reference']);
        $status = $transaction->status ?? null;
        if ($transaction === null || !in_array($status, ['success', 'failed', 'abandoned', 'reversed'], true)) {
            return self::PENDING;
        }
        if ($status !== 'success') {
            $this->db->update('purchase', ['status' => self::FAILED], ['id' => $row['id'], 'status' => self::PENDING], ['id' => ParameterType::BINARY]);

            return self::FAILED;
        }
        $this->paystack->assertAmount($transaction, $row['reference'], (int) $row['total'] * 100);

        $fees = Paystack::francs(max(0, (int) ($transaction->fees ?? 0)));
        $rate = is_numeric($this->commission) ? max(0, min(50, (int) $this->commission)) : self::COMMISSION_DEFAULT;
        $this->db->transactional(function () use ($row, $fees, $rate, $transaction): void {
            // Applied once: the purchase still pending is the one that turns paid.
            $done = $this->db->executeStatement(
                'UPDATE purchase SET status = ?, fees = ?, channel = ?, paid_at = ? WHERE id = ? AND status = ?',
                [self::PAID, $fees, is_string($transaction->channel ?? null) ? mb_substr($transaction->channel, 0, 32) : null, time(), $row['id'], self::PENDING],
                [ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING, ParameterType::INTEGER, ParameterType::BINARY, ParameterType::STRING],
            );
            if ($done !== 1) {
                return;
            }
            // A coupon used counts once paid (PR 6).
            $this->db->executeStatement(
                'UPDATE listing_coupon c JOIN purchase_item i ON i.coupon_id = c.id SET c.uses = c.uses + 1 WHERE i.purchase_id = ?',
                [$row['id']],
                [ParameterType::BINARY],
            );
            // What was paid leaves the basket (PR 4).
            $this->db->executeStatement(
                'DELETE b FROM basket_item b JOIN purchase_item i ON i.listing_id = b.listing_id WHERE i.purchase_id = ? AND b.user_id = ?',
                [$row['id'], $row['user_id']],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            $items = $this->db->fetchAllAssociative('SELECT id, price FROM purchase_item WHERE purchase_id = ? ORDER BY id', [$row['id']], [ParameterType::BINARY]);
            foreach (self::shares($fees, array_map(static fn(array $i): int => (int) $i['price'], $items)) as $n => $share) {
                $this->db->update('purchase_item', [
                    'fee_share' => $share,
                    'commission' => intdiv((int) $items[$n]['price'] * $rate + 50, 100),
                ], ['id' => $items[$n]['id']], ['id' => ParameterType::BINARY]);
            }
        });

        return self::PAID;
    }

    /**
     * The fees shared in proportion to the prices, the rounding left on the last line: the shares add up to them.
     *
     * @param list<int> $prices
     * @return list<int>
     */
    public static function shares(int $fees, array $prices): array
    {
        $total = array_sum($prices);
        $shares = [];
        foreach ($prices as $n => $price) {
            $shares[] = $total === 0 ? 0 : intdiv($fees * $price, $total);
        }
        if ($shares !== []) {
            $shares[array_key_last($shares)] += $fees - array_sum($shares);
        }

        return $shares;
    }

    /**
     * What this person bought and paid, the latest first: the course, the company that sells it, the sheet.
     *
     * @return list<array<string,mixed>>
     */
    public function mine(UserEntity $buyer): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT i.course_id, i.workspace_id, i.title, i.price, p.paid_at, w.name AS company, l.community_open,
                    e.completed_at, rf.status AS refund_status, rf.refusal AS refund_refusal, x.id AS certificate_id, x.code AS certificate_code, x.pdf AS certificate_pdf
             FROM purchase_item i
             JOIN purchase p ON p.id = i.purchase_id AND p.status = 'paid'
             JOIN workspace w ON w.id = i.workspace_id
             LEFT JOIN listing l ON l.id = i.listing_id
             LEFT JOIN enrollment e ON e.course_id = i.course_id AND e.user_id = p.user_id
             LEFT JOIN purchase_refund rf ON rf.purchase_item_id = i.id
             LEFT JOIN certificate x ON x.item_kind = 'course' AND x.item_id = i.course_id AND x.user_id = p.user_id AND x.revoked_at IS NULL
             WHERE p.user_id = ? AND i.course_id IS NOT NULL
             ORDER BY p.paid_at DESC, i.id ASC",
            [$buyer->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );

        return array_map(static fn(array $row): array => [
            'course_id' => Uuid::fromBytes($row['course_id'])->toString(),
            'workspace_id' => Uuid::fromBytes($row['workspace_id'])->toString(),
            'title' => $row['title'],
            'company' => $row['company'],
            'price' => (int) $row['price'],
            'paid_at' => (int) $row['paid_at'],
            'community_open' => (bool) $row['community_open'],
            'completed' => $row['completed_at'] !== null,
            // Asked, granted or refused (decided on 16/11): what My purchases says of it.
            'refund' => $row['refund_status'] === null ? null : ['status' => $row['refund_status'], 'refusal' => $row['refund_refusal']],
            'certificate' => $row['certificate_id'] === null ? null : ['id' => Uuid::fromBytes($row['certificate_id'])->toString(), 'code' => $row['certificate_code'], 'pdf' => $row['certificate_pdf']],
        ], $rows);
    }

    /** Whether this person, by id, bought and paid this course, by id. */
    public function owns(string $user, string $course): bool
    {
        return (bool) $this->db->fetchOne(
            "SELECT 1 FROM purchase_item i JOIN purchase p ON p.id = i.purchase_id AND p.status = 'paid' WHERE p.user_id = ? AND i.course_id = ? AND " . PurchaseAccess::NOT_REFUNDED . ' LIMIT 1',
            [$user, $course],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
    }

    /** Whether this person, by id, is of this company, by id: its owner or a member. */
    public function isMember(string $user, string $workspace): bool
    {
        // Its owner, or a member.
        return (bool) $this->db->fetchOne(
            "SELECT 1 FROM workspace w WHERE w.id = ? AND (w.owner_id = ? OR EXISTS (SELECT 1 FROM workspace_membership m WHERE m.workspace_id = w.id AND m.user_id = ? AND m.status = 'active'))",
            [$workspace, $user, $user],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY],
        );
    }
}
