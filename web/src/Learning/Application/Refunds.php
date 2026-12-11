<?php

declare(strict_types=1);

namespace Learning\Application;

use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Exceptions\UnknownOutcomeException;
use Billing\Infrastructure\Payments\Paystack\Paystack;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Learning\Domain\Events\RefundDecidedEvent;
use Psr\EventDispatcher\EventDispatcherInterface;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;

/**
 * The refunds of the market place (lot 6, palier 6, decided on 16/11). The buyer asks, with a reason, within the
 * delay set by the super-admin and while less than half of the course is finished; the super-admin grants it, and
 * Paystack refunds the line, or refuses it with a reason. Granted, the course closes to its buyer, a certificate
 * of it is revoked, and the sale leaves the next payout. The buyer is told by e-mail and in My purchases.
 */
class Refunds
{
    public const REQUESTED = 'requested';
    /** Taken by a super-admin while it is decided: a second click finds it decided already. */
    public const PROCESSING = 'processing';
    public const REFUSED = 'refused';
    /** Asked of Paystack: the course is closed already. */
    public const SENT = 'sent';
    public const PROCESSED = 'processed';
    public const FAILED = 'failed';

    /** The delay while the super-admin has set none: the one shown under Settings, Billing. */
    private const DAYS_DEFAULT = 14;

    public function __construct(
        private Connection $db,
        private Paystack $paystack,
        private EventDispatcherInterface $events,
        #[Inject('option.market.refund_days')]
        private mixed $days = null,
    ) {
    }

    /** The delay in days; 0, no refund on the market place. */
    public function days(): int
    {
        return is_numeric($this->days) ? max(0, min(60, (int) $this->days)) : self::DAYS_DEFAULT;
    }

    /**
     * Whether this line of a purchase may still be refunded: within the delay, less than half finished, not asked.
     *
     * @param array<string,mixed> $line paid_at, course_id, user_id, refund_status
     */
    public function refundable(array $line): bool
    {
        return $line['refund_status'] === null
            && $this->days() > 0
            && (int) $line['paid_at'] + $this->days() * 86400 >= time()
            && $this->finishedShare((string) $line['course_id'], (string) $line['user_id']) < 0.5;
    }

    /**
     * Asked by the buyer for a course they paid, with a reason.
     *
     * @throws InvalidArgumentException
     */
    public function request(UserEntity $buyer, mixed $courseId, mixed $reason): void
    {
        $reason = is_string($reason) ? trim($reason) : '';
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw new InvalidArgumentException('Say why, in 1000 characters at most.');
        }
        $line = is_string($courseId) && Uuid::isValid($courseId) ? $this->db->fetchAssociative(
            "SELECT i.id, i.course_id, p.user_id, p.paid_at, r.status AS refund_status
             FROM purchase_item i JOIN purchase p ON p.id = i.purchase_id AND p.status = 'paid'
             LEFT JOIN purchase_refund r ON r.purchase_item_id = i.id
             WHERE p.user_id = ? AND i.course_id = ? ORDER BY p.paid_at DESC LIMIT 1",
            [$buyer->getId()->getValue()->getBytes(), Uuid::fromString($courseId)->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        ) : false;
        if ($line === false) {
            throw new InvalidArgumentException('This course is not among your purchases.');
        }
        if (!$this->refundable($line)) {
            throw new InvalidArgumentException('This course can no longer be refunded: past the delay, half of it followed, or asked already.');
        }
        $this->db->insert('purchase_refund', [
            'id' => Uuid::uuid7()->getBytes(),
            'purchase_item_id' => $line['id'],
            'status' => self::REQUESTED,
            'reason' => $reason,
            'created_at' => time(),
        ], ['id' => ParameterType::BINARY, 'purchase_item_id' => ParameterType::BINARY]);
    }

    /**
     * For the super-admin: the requests to decide, the oldest first, then the latest decided.
     *
     * @return array{requested: list<array<string,mixed>>, decided: list<array<string,mixed>>}
     */
    public function queue(): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT r.*, i.title, i.price, i.course_id, p.user_id, p.paid_at, p.reference, w.name AS company, u.first_name, u.last_name, u.email
             FROM purchase_refund r
             JOIN purchase_item i ON i.id = r.purchase_item_id
             JOIN purchase p ON p.id = i.purchase_id
             JOIN workspace w ON w.id = i.workspace_id
             LEFT JOIN user u ON u.id = p.user_id
             ORDER BY r.created_at ASC, r.id ASC",
        );
        $views = array_map(fn(array $row): array => [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'status' => $row['status'],
            'reason' => $row['reason'],
            'refusal' => $row['refusal'],
            'title' => $row['title'],
            'price' => (int) $row['price'],
            'company' => $row['company'],
            'buyer' => trim($row['first_name'] . ' ' . $row['last_name']),
            'email' => $row['email'],
            'paid_at' => (int) $row['paid_at'],
            'asked_at' => (int) $row['created_at'],
            'decided_at' => $row['decided_at'] === null ? null : (int) $row['decided_at'],
            'decided_by' => $row['decided_by'],
            'finished' => $row['user_id'] === null ? 0 : (int) round(100 * $this->finishedShare((string) $row['course_id'], (string) $row['user_id'])),
        ], $rows);

        return [
            'requested' => array_values(array_filter($views, static fn(array $v): bool => $v['status'] === self::REQUESTED)),
            'decided' => array_slice(array_reverse(array_values(array_filter($views, static fn(array $v): bool => $v['status'] !== self::REQUESTED))), 0, 50),
        ];
    }

    /**
     * Granted, Paystack refunds the line and the course closes; refused, with a reason. The buyer is told.
     *
     * @throws InvalidArgumentException
     * @throws UnknownOutcomeException when Paystack gave no clear answer: the request stays taken, to be checked
     * @throws PaymentException when Paystack does not take the refund: nothing changes
     */
    public function decide(string $id, string $decision, mixed $reason, UserEntity $by): void
    {
        $row = Uuid::isValid($id) ? $this->db->fetchAssociative(
            "SELECT r.*, i.title, i.price, i.course_id, i.workspace_id, p.user_id, p.reference, u.first_name, u.email, u.language
             FROM purchase_refund r JOIN purchase_item i ON i.id = r.purchase_item_id JOIN purchase p ON p.id = i.purchase_id
             LEFT JOIN user u ON u.id = p.user_id WHERE r.id = ?",
            [Uuid::fromString($id)->getBytes()],
            [ParameterType::BINARY],
        ) : false;
        if ($row === false || !in_array($decision, ['grant', 'refuse'], true)) {
            throw new InvalidArgumentException('This request does not exist.');
        }
        if ($row['status'] !== self::REQUESTED) {
            throw new InvalidArgumentException('This request is decided already.');
        }
        $reason = is_string($reason) ? mb_substr(trim($reason), 0, 500) : '';
        if ($decision === 'refuse' && $reason === '') {
            throw new InvalidArgumentException('Say why, for the buyer.');
        }
        $who = mb_substr(trim($by->getFirstName()->value . ' ' . $by->getLastName()->value), 0, 255);
        $changes = ['decided_at' => time(), 'decided_by' => $who];
        // Taken once, before Paystack is asked: a second click, or another super-admin, finds it decided already.
        $claimed = $this->db->executeStatement(
            'UPDATE purchase_refund SET status = ?, decided_at = ?, decided_by = ? WHERE id = ? AND status = ?',
            [self::PROCESSING, $changes['decided_at'], $who, $row['id'], self::REQUESTED],
            [ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING, ParameterType::BINARY, ParameterType::STRING],
        );
        if ($claimed !== 1) {
            throw new InvalidArgumentException('This request is decided already.');
        }
        if ($decision === 'grant') {
            try {
                $changes += ['status' => self::SENT, 'paystack_refund_id' => $this->paystack->refund((string) $row['reference'], (int) $row['price'], (string) $row['title'])];
            } catch (PaymentException $error) {
                // Refused there, the request waits again as it was. With no clear answer it may be refunded: it
                // stays taken, never refunded twice, until the super-admin has checked with Paystack.
                if (!$error instanceof UnknownOutcomeException) {
                    $this->db->update('purchase_refund', ['status' => self::REQUESTED, 'decided_at' => null, 'decided_by' => null], ['id' => $row['id']], ['id' => ParameterType::BINARY]);
                }
                throw $error;
            }
        } else {
            $changes += ['status' => self::REFUSED, 'refusal' => $reason];
        }
        $this->db->update('purchase_refund', $changes, ['id' => $row['id']], ['id' => ParameterType::BINARY]);
        if ($decision === 'grant' && $row['user_id'] !== null) {
            $this->db->executeStatement(
                "UPDATE certificate SET revoked_at = ?, revoked_by = ?, revoked_reason = 'Formation remboursée.'
                 WHERE item_kind = 'course' AND item_id = ? AND user_id = ? AND revoked_at IS NULL",
                [time(), $who, $row['course_id'], $row['user_id']],
                [ParameterType::INTEGER, ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY],
            );
        }
        if (is_string($row['email']) && $row['email'] !== '') {
            $this->events->dispatch(new RefundDecidedEvent((string) $row['email'], (string) $row['first_name'], (string) ($row['language'] ?? 'fr-FR'), (string) $row['title'], (int) $row['price'], $decision === 'grant', $reason === '' ? null : $reason));
        }
    }

    /** What Paystack says of a refund it took: done, or failed. */
    public function settled(mixed $paystackId, bool $done): void
    {
        if (is_scalar($paystackId) && (string) $paystackId !== '') {
            $this->db->executeStatement(
                'UPDATE purchase_refund SET status = ? WHERE paystack_refund_id = ? AND status = ?',
                [$done ? self::PROCESSED : self::FAILED, (string) $paystackId, self::SENT],
            );
        }
    }

    /** The share of the lessons of a course this person finished, from 0 to 1. */
    private function finishedShare(string $course, string $user): float
    {
        $total = (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM lesson l JOIN course_section s ON s.id = l.course_section_id WHERE s.course_id = ?',
            [$course],
            [ParameterType::BINARY],
        );
        if ($total === 0) {
            return 0.0;
        }
        $done = (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM lesson_progress p JOIN lesson l ON l.id = p.lesson_id JOIN course_section s ON s.id = l.course_section_id
             WHERE s.course_id = ? AND p.user_id = ? AND p.completed_at IS NOT NULL',
            [$course, $user],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        return $done / $total;
    }
}
