<?php

declare(strict_types=1);

namespace Billing\Application\Services;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The minutes of video of each person, as the limits per seat of Claude Team
 * (décision du 10/11): each Creator seat comes with its minutes per 30-day
 * window, and one who reaches theirs does not hold the others back. Beyond,
 * the minutes bought in advance take over, as the usage credits of Claude:
 * turned on by the owner, valid 12 months, never refunded, within a monthly
 * cap for the company and one per person.
 *
 * Everything is read and written under row locks, in one transaction: two
 * uploads at once never take the same minute.
 */
class CreatorMinutes
{
    /** The credits are valid this long, as the usage credits of Claude. */
    public const VALIDITY = '+12 months';

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** False when neither the included minutes nor the minutes in advance cover it. Nothing is taken then. */
    public function consume(WorkspaceEntity $workspace, UserEntity $user, int $seconds): bool
    {
        if ($seconds <= 0) {
            throw new InvalidArgumentException('Minutes are consumed by a positive amount.');
        }
        $subscription = $workspace->getEntitledSubscription();
        if ($subscription === null) {
            return false;
        }

        $minutes = $subscription->getPlan()->getVideoMinutesCap();
        $cap = $minutes === null ? null : $minutes * 60;
        $end = $subscription->usageWindowEnd()->format('Y-m-d H:i:s');
        [$ws, $me] = [$this->bytes($workspace->getId()), $this->bytes($user->getId())];

        // The rows exist before the transaction, and the company is locked first: no deadlock between two uploads.
        $this->ensureRows($this->connection(), $ws, $me);

        return $this->connection()->transactional(function (Connection $db) use ($ws, $me, $cap, $end, $seconds): bool {
            $company = $db->fetchAssociative(
                'SELECT credits_enabled, credit_limit_seconds, credit_seconds, credit_month FROM workspace_usage WHERE workspace_id = ? FOR UPDATE',
                [$ws],
                [ParameterType::BINARY],
            );
            $member = $db->fetchAssociative(
                'SELECT video_seconds, window_end, credit_seconds, credit_month, credit_limit_seconds FROM member_usage WHERE workspace_id = ? AND user_id = ? FOR UPDATE',
                [$ws, $me],
                [ParameterType::BINARY, ParameterType::BINARY],
            );

            $month = (new DateTimeImmutable())->format('Y-m');
            $used = $member['window_end'] === $end ? (int) $member['video_seconds'] : 0;
            $included = $cap === null ? $seconds : min($seconds, max(0, $cap - $used));
            $extra = $seconds - $included;

            if ($extra > 0) {
                $memberSpent = $member['credit_month'] === $month ? (int) $member['credit_seconds'] : 0;
                $companySpent = $company['credit_month'] === $month ? (int) $company['credit_seconds'] : 0;
                if (
                    !(bool) $company['credits_enabled']
                    || ($company['credit_limit_seconds'] !== null && $companySpent + $extra > (int) $company['credit_limit_seconds'])
                    || ($member['credit_limit_seconds'] !== null && $memberSpent + $extra > (int) $member['credit_limit_seconds'])
                    || !$this->takeCredits($db, $ws, $extra)
                ) {
                    return false;
                }
                $db->executeStatement(
                    'UPDATE member_usage SET credit_seconds = ?, credit_month = ? WHERE workspace_id = ? AND user_id = ?',
                    [$memberSpent + $extra, $month, $ws, $me],
                    [ParameterType::INTEGER, ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY],
                );
                $db->executeStatement(
                    'UPDATE workspace_usage SET credit_seconds = ?, credit_month = ? WHERE workspace_id = ?',
                    [$companySpent + $extra, $month, $ws],
                    [ParameterType::INTEGER, ParameterType::STRING, ParameterType::BINARY],
                );
            }

            $db->executeStatement(
                'UPDATE member_usage SET video_seconds = ?, window_end = ? WHERE workspace_id = ? AND user_id = ?',
                [$used + $included, $end, $ws, $me],
                [ParameterType::INTEGER, ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY],
            );

            return true;
        });
    }

    /**
     * Gives back a video that failed on our side, which costs nothing: the
     * included minutes first, the rest as minutes in advance.
     */
    public function release(WorkspaceEntity $workspace, UserEntity $user, int $seconds): void
    {
        $subscription = $workspace->getEntitledSubscription();
        $end = $subscription?->usageWindowEnd()->format('Y-m-d H:i:s');
        [$ws, $me] = [$this->bytes($workspace->getId()), $this->bytes($user->getId())];

        $this->ensureRows($this->connection(), $ws, $me);
        $this->connection()->transactional(function (Connection $db) use ($ws, $end, $me, $seconds): void {
            $db->fetchOne('SELECT 1 FROM workspace_usage WHERE workspace_id = ? FOR UPDATE', [$ws], [ParameterType::BINARY]);
            $used = (int) $db->fetchOne(
                'SELECT IF(window_end = ?, video_seconds, 0) FROM member_usage WHERE workspace_id = ? AND user_id = ? FOR UPDATE',
                [$end, $ws, $me],
                [ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY],
            );
            $back = min($used, $seconds);
            $db->executeStatement(
                'UPDATE member_usage SET video_seconds = ? WHERE workspace_id = ? AND user_id = ?',
                [$used - $back, $ws, $me],
                [ParameterType::INTEGER, ParameterType::BINARY, ParameterType::BINARY],
            );
            if ($seconds > $back) {
                $this->insertCredit($db, $ws, $seconds - $back, null);
            }
        });
    }

    /** Minutes bought in advance, once paid. */
    public function grant(WorkspaceEntity $workspace, int $seconds, ?Id $order): void
    {
        $this->insertCredit($this->connection(), $this->bytes($workspace->getId()), $seconds, $order);
    }

    /** The owner turns the minutes in advance on or off, and caps what the company spends of them each month. */
    public function configure(WorkspaceEntity $workspace, bool $enabled, ?int $limitSeconds): void
    {
        $ws = $this->bytes($workspace->getId());
        $db = $this->connection();
        $this->ensureRows($db, $ws, null);
        $db->executeStatement(
            'UPDATE workspace_usage SET credits_enabled = ?, credit_limit_seconds = ? WHERE workspace_id = ?',
            [$enabled ? 1 : 0, $limitSeconds, $ws],
            [ParameterType::INTEGER, $limitSeconds === null ? ParameterType::NULL : ParameterType::INTEGER, ParameterType::BINARY],
        );
    }

    /** What one person may spend of the minutes in advance each month. Null: no cap of their own. */
    public function limitMember(WorkspaceEntity $workspace, UserEntity $user, ?int $limitSeconds): void
    {
        [$ws, $me] = [$this->bytes($workspace->getId()), $this->bytes($user->getId())];
        $db = $this->connection();
        $this->ensureRows($db, $ws, $me);
        $db->executeStatement(
            'UPDATE member_usage SET credit_limit_seconds = ? WHERE workspace_id = ? AND user_id = ?',
            [$limitSeconds, $ws, $me],
            [$limitSeconds === null ? ParameterType::NULL : ParameterType::INTEGER, ParameterType::BINARY, ParameterType::BINARY],
        );
    }

    /**
     * For reading: the minutes in advance of the company, and the use of each person.
     *
     * @return array{credits:array{enabled:bool,limit_seconds:?int,spent_seconds:int,balance_seconds:int},members:array<string,array{used_seconds:int,credit_seconds:int,limit_seconds:?int}>}
     */
    public function overview(WorkspaceEntity $workspace): array
    {
        $ws = $this->bytes($workspace->getId());
        $db = $this->connection();
        $month = (new DateTimeImmutable())->format('Y-m');
        $end = $workspace->getEntitledSubscription()?->usageWindowEnd()->format('Y-m-d H:i:s');

        $company = $db->fetchAssociative('SELECT credits_enabled, credit_limit_seconds, credit_seconds, credit_month FROM workspace_usage WHERE workspace_id = ?', [$ws], [ParameterType::BINARY]) ?: [];
        $balance = (int) $db->fetchOne('SELECT COALESCE(SUM(remaining), 0) FROM usage_credit WHERE workspace_id = ? AND expires_at > NOW()', [$ws], [ParameterType::BINARY]);

        $members = [];
        $rows = $db->fetchAllAssociative('SELECT LOWER(HEX(user_id)) user, video_seconds, window_end, credit_seconds, credit_month, credit_limit_seconds FROM member_usage WHERE workspace_id = ?', [$ws], [ParameterType::BINARY]);
        foreach ($rows as $row) {
            $members[$row['user']] = [
                'used_seconds' => $row['window_end'] === $end ? (int) $row['video_seconds'] : 0,
                'credit_seconds' => $row['credit_month'] === $month ? (int) $row['credit_seconds'] : 0,
                'limit_seconds' => $row['credit_limit_seconds'] === null ? null : (int) $row['credit_limit_seconds'],
            ];
        }

        return [
            'credits' => [
                'enabled' => (bool) ($company['credits_enabled'] ?? false),
                'limit_seconds' => isset($company['credit_limit_seconds']) ? (int) $company['credit_limit_seconds'] : null,
                'spent_seconds' => ($company['credit_month'] ?? null) === $month ? (int) $company['credit_seconds'] : 0,
                'balance_seconds' => $balance,
            ],
            'members' => $members,
        ];
    }

    /** The oldest to expire first. False, and nothing taken, when they do not cover it. */
    private function takeCredits(Connection $db, string $ws, int $seconds): bool
    {
        $credits = $db->fetchAllAssociative(
            'SELECT id, remaining FROM usage_credit WHERE workspace_id = ? AND remaining > 0 AND expires_at > NOW() ORDER BY expires_at, id FOR UPDATE',
            [$ws],
            [ParameterType::BINARY],
        );
        if (array_sum(array_map('intval', array_column($credits, 'remaining'))) < $seconds) {
            return false;
        }
        foreach ($credits as $credit) {
            if ($seconds === 0) {
                break;
            }
            $take = min($seconds, (int) $credit['remaining']);
            $db->executeStatement('UPDATE usage_credit SET remaining = remaining - ? WHERE id = ?', [$take, $credit['id']], [ParameterType::INTEGER, ParameterType::BINARY]);
            $seconds -= $take;
        }

        return true;
    }

    private function insertCredit(Connection $db, string $ws, int $seconds, ?Id $order): void
    {
        $now = new DateTimeImmutable();
        $db->executeStatement(
            'INSERT INTO usage_credit (id, workspace_id, order_id, seconds, remaining, expires_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                (new Id())->getValue()->getBytes(),
                $ws,
                $order?->getValue()->getBytes(),
                $seconds,
                $seconds,
                $now->modify(self::VALIDITY)->format('Y-m-d H:i:s'),
                $now->format('Y-m-d H:i:s'),
            ],
            [ParameterType::BINARY, ParameterType::BINARY, $order === null ? ParameterType::NULL : ParameterType::BINARY, ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING],
        );
    }

    private function ensureRows(Connection $db, string $ws, ?string $me): void
    {
        $db->executeStatement(
            'INSERT IGNORE INTO workspace_usage (workspace_id, members)'
            . " SELECT ?, COUNT(*) FROM workspace_membership WHERE workspace_id = ? AND status = 'active'",
            [$ws, $ws],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if ($me !== null) {
            $db->executeStatement('INSERT IGNORE INTO member_usage (workspace_id, user_id) VALUES (?, ?)', [$ws, $me], [ParameterType::BINARY, ParameterType::BINARY]);
        }
    }

    private function bytes(Id $id): string
    {
        return $id->getValue()->getBytes();
    }

    private function connection(): Connection
    {
        return $this->em->getConnection();
    }
}
