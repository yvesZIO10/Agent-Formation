<?php

declare(strict_types=1);

namespace Learning\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;

/**
 * The figures of the platform for the super-admin (lot 6, palier 7, PR 1): the companies, their published courses,
 * their active learners over 30 days, the courses finished, and what the market place sold, kept and paid out.
 * Read across the companies: only the super-admin reaches them.
 */
class PlatformFigures
{
    /** The window of the active learners: a lesson opened or played in it. */
    public const ACTIVE_DAYS = 30;

    /** ponytail: one page of companies, sorted by activity; a cursor once there are more. */
    private const COMPANIES_MAX = 500;

    /** The lines paid and not refunded, `i` being the line. */
    private const PAID_NOT_REFUNDED = "JOIN purchase pu ON pu.id = i.purchase_id AND pu.status = 'paid'
             WHERE NOT EXISTS (SELECT 1 FROM purchase_refund rf WHERE rf.purchase_item_id = i.id AND rf.status IN ('sent', 'processed'))";

    public function __construct(
        private Connection $db,
        private Refunds $refunds,
    ) {
    }

    /**
     * The whole platform at a glance.
     *
     * @return array<string,int>
     */
    public function platform(): array
    {
        $since = $this->since();
        $row = $this->db->fetchAssociative(
            "SELECT
                (SELECT COUNT(DISTINCT c.workspace_id) FROM course c WHERE c.status = 'published') AS teaching,
                (SELECT COUNT(*) FROM course c WHERE c.status = 'published') AS courses,
                (SELECT COUNT(DISTINCT p.user_id) FROM lesson_progress p WHERE p.updated_at >= ?) AS active,
                (SELECT COUNT(*) FROM enrollment e WHERE e.completed_at IS NOT NULL) AS completed,
                (SELECT COUNT(*) FROM enrollment e WHERE e.completed_at >= ?) AS completed_recent,
                (SELECT COUNT(*) FROM listing l WHERE l.status = 'live') AS on_sale,
                (SELECT COALESCE(SUM(amount), 0) FROM payout WHERE status = 'success') AS paid_out",
            [$since, $since],
            [ParameterType::STRING, ParameterType::STRING],
        ) ?: [];
        $sales = $this->db->fetchAssociative(
            'SELECT COUNT(*) AS n, COALESCE(SUM(i.price), 0) AS sold, COALESCE(SUM(i.commission), 0) AS commission, COALESCE(SUM(i.fee_share), 0) AS fees
             FROM purchase_item i ' . self::PAID_NOT_REFUNDED,
        ) ?: [];
        $due = (int) $this->db->fetchOne(
            "SELECT COALESCE(SUM(i.price - COALESCE(i.commission, 0) - COALESCE(i.fee_share, 0)), 0) FROM purchase_item i
             JOIN purchase p ON p.id = i.purchase_id AND p.status = 'paid'
             LEFT JOIN purchase_refund rf ON rf.purchase_item_id = i.id
             WHERE i.payout_id IS NULL AND (rf.id IS NULL OR rf.status = 'refused') AND p.paid_at <= ?",
            [time() - $this->refunds->days() * 86400],
            [ParameterType::INTEGER],
        );

        return array_map('intval', $row + [
            'sales' => $sales['n'] ?? 0,
            'sold' => $sales['sold'] ?? 0,
            'commission' => $sales['commission'] ?? 0,
            'fees' => $sales['fees'] ?? 0,
            'due' => $due,
        ]);
    }

    /**
     * Each company, the most active first; or one of them.
     *
     * @return list<array<string,mixed>>
     */
    public function companies(?string $id = null): array
    {
        $since = $this->since();
        $only = $id !== null && Uuid::isValid($id) ? ' WHERE w.id = ?' : '';
        $params = [$since];
        $types = [ParameterType::STRING];
        if ($only !== '') {
            $params[] = Uuid::fromString((string) $id)->getBytes();
            $types[] = ParameterType::BINARY;
        }
        $rows = $this->db->fetchAllAssociative(
            "SELECT w.id, w.name, w.created_at,
                -- The owner counts, whether or not a membership names them.
                (SELECT COUNT(*) FROM workspace_membership m WHERE m.workspace_id = w.id AND m.status = 'active' AND (w.owner_id IS NULL OR m.user_id <> w.owner_id)) + (w.owner_id IS NOT NULL) AS members,
                (SELECT COUNT(*) FROM course c WHERE c.workspace_id = w.id AND c.status = 'published') AS courses,
                (SELECT COUNT(DISTINCT p.user_id) FROM lesson_progress p WHERE p.workspace_id = w.id AND p.updated_at >= ?) AS active,
                (SELECT COUNT(*) FROM enrollment e WHERE e.workspace_id = w.id AND e.completed_at IS NOT NULL) AS completed,
                (SELECT COUNT(*) FROM listing l WHERE l.workspace_id = w.id AND l.status = 'live') AS on_sale,
                (SELECT COALESCE(SUM(i.price), 0) FROM purchase_item i " . self::PAID_NOT_REFUNDED . ' AND i.workspace_id = w.id) AS sold,
                (SELECT COALESCE(SUM(i.commission), 0) FROM purchase_item i ' . self::PAID_NOT_REFUNDED . " AND i.workspace_id = w.id) AS commission
             FROM workspace w{$only}
             ORDER BY active DESC, courses DESC, sold DESC, w.created_at DESC
             LIMIT " . self::COMPANIES_MAX,
            $params,
            $types,
        );

        return array_map(static fn(array $row): array => [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'name' => $row['name'],
            'created_at' => strtotime((string) $row['created_at']) ?: null,
            'members' => (int) $row['members'],
            'courses' => (int) $row['courses'],
            'active' => (int) $row['active'],
            'completed' => (int) $row['completed'],
            'on_sale' => (int) $row['on_sale'],
            'sold' => (int) $row['sold'],
            'commission' => (int) $row['commission'],
        ], $rows);
    }

    private function since(): string
    {
        return gmdate('Y-m-d H:i:s', time() - self::ACTIVE_DAYS * 86400);
    }
}
