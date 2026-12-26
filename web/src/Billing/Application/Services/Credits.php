<?php

declare(strict_types=1);

namespace Billing\Application\Services;

use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Exceptions\InsufficientCreditsException;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Presentation\Security\CanonicalPublicUrl;
use Psr\Container\ContainerInterface;
use Shared\Infrastructure\Email\EmailService;
use Shared\Infrastructure\Notifications\Notifications;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The unified credit of a company, exactly as in Avatawork (décision du 06/12): BillingService, WorkspaceCreditLedger,
 * the subscription's credits used first and the added credits after.
 *
 *  - The plan gives credits per seat, to the company, every 30 days (`usageWindowEnd`), even when paid by the year;
 *    what is left is not carried over. Read here, so that they come back without a scheduled task.
 *  - Then the added credits (packs, any amount, restitutions): they do not expire, but need an active subscription,
 *    as the one-time plans of Avatawork.
 *  - A long action reserves its estimate (`allocated`) and settles the real price at the end; ours to fail, it gives
 *    everything back.
 *  - Nothing covers it: refused before it starts. What an action already started costs past the balance is a debt,
 *    never written off (audit sécurité du 11/12: thirty answers started at once on 0.01 credit were free): nothing new
 *    starts until it is paid, by a recharge or by the credits of the next 30 days.
 *
 * Every change runs in one transaction on the locked row of the company (SELECT … FOR UPDATE): two debits at once never
 * read the same balance. Every debit and every addition is journaled in `credit_entry`, with who spent it.
 */
class Credits
{
    public function __construct(
        private EntityManagerInterface $em,
        // Read when needed: the e-mails are paid in credits, so the mailer needs this service first.
        private ?ContainerInterface $container = null,
    ) {
    }

    /**
     * For reading: what the company has now.
     *
     * @return array{included:float,plan:float,added:float,allocated:float,available:float,renews_at:?int}
     */
    public function balance(WorkspaceEntity $workspace): array
    {
        $subscription = $workspace->getEntitledSubscription();
        $row = $this->db()->fetchAssociative(
            'SELECT plan_used, window_end, credits, allocated FROM workspace_credit WHERE workspace_id = ?',
            [$this->bytes($workspace->getId())],
            [ParameterType::BINARY],
        ) ?: ['plan_used' => 0, 'window_end' => null, 'credits' => 0, 'allocated' => 0];

        return $this->state($subscription, $row);
    }

    /**
     * What each member spent in the current 30 days, and on what (crédit unifié, PR 4). A debit without a person
     * (an Agent Live's visitor, a day of storage, a job of the platform) is under `id` null.
     *
     * @return list<array{id:?string,name:?string,email:?string,total:float,kinds:array<string,float>}>
     */
    public function spent(WorkspaceEntity $workspace): array
    {
        $since = $this->windowStart($workspace);
        $rows = $this->db()->fetchAllAssociative(
            'SELECT e.user_id, u.first_name, u.last_name, u.email, e.kind, -SUM(e.amount) AS spent FROM credit_entry e'
                . ' LEFT JOIN user u ON u.id = e.user_id'
                . ' WHERE e.workspace_id = ? AND e.amount < 0 AND e.created_at >= ? GROUP BY e.user_id, u.first_name, u.last_name, u.email, e.kind',
            [$this->bytes($workspace->getId()), $since->format('Y-m-d H:i:s')],
            [ParameterType::BINARY, ParameterType::STRING],
        );
        $people = [];
        foreach ($rows as $row) {
            $id = $row['user_id'] === null ? null : \Ramsey\Uuid\Uuid::fromBytes($row['user_id'])->toString();
            $person = &$people[$id ?? ''];
            $person ??= [
                'id' => $id,
                'name' => $id === null ? null : (trim($row['first_name'] . ' ' . $row['last_name']) ?: null),
                'email' => $row['email'],
                'total' => 0.0,
                'kinds' => [],
            ];
            $person['total'] = round($person['total'] + (float) $row['spent'], 6);
            $person['kinds'][$row['kind']] = round((float) $row['spent'], 6);
            unset($person);
        }
        usort($people, static fn(array $a, array $b): int => $b['total'] <=> $a['total']);

        return $people;
    }

    /**
     * Claude-like personal usage summary for a single member inside a company workspace.
     *
     * Privacy invariant:
     *  - Individual metrics (`me`) are strictly filtered to `workspace_id = ? AND user_id = ?`.
     *  - Raw provider/model references (`credit_entry.reference`) are never returned.
     *  - Company metrics (`company`) expose only high-level aggregate pool & reset timing, never other
     *    members' individual spend, identities, plan prices, or invoices.
     *
     * @return array{
     *     cycle: array{started_at:int,renews_at:?int,days_elapsed:int,days_total:int,pace_pct:?float},
     *     me: array{
     *         spent_cycle:float,
     *         spent_today:float,
     *         cap:?float,
     *         cap_left:?float,
     *         cap_pct:?float,
     *         kinds:list<array{kind:string,amount:float}>,
     *         recent:list<array{id:string,kind:string,amount:float,created_at:int}>
     *     },
     *     company: array{
     *         plan:float,
     *         plan_used:float,
     *         plan_left:float,
     *         plan_pct:float,
     *         my_share_pct:float,
     *         added:float,
     *         allocated:float,
     *         available:float,
     *         negative:float
     *     }
     * }
     */
    public function memberUsage(WorkspaceEntity $workspace, UserEntity $user): array
    {
        $now = new DateTimeImmutable();
        $balance = $this->balance($workspace);
        $subscription = $workspace->getEntitledSubscription();
        $windowEnd = $subscription?->usageWindowEnd();
        $windowStart = $this->windowStart($workspace);

        if ($windowEnd !== null) {
            $cycleSeconds = max(1, $windowEnd->getTimestamp() - $windowStart->getTimestamp());
            $elapsedSeconds = max(0, min($cycleSeconds, $now->getTimestamp() - $windowStart->getTimestamp()));
            $daysTotal = max(1, (int) round($cycleSeconds / 86400));
            $daysElapsed = max(1, min($daysTotal, (int) floor($elapsedSeconds / 86400) + 1));
            $pacePct = round(($elapsedSeconds / $cycleSeconds) * 100, 1);
        } else {
            $daysTotal = 30;
            $daysElapsed = 30;
            $pacePct = null;
        }

        $wsBytes = $this->bytes($workspace->getId());
        $userBytes = $this->bytes($user->getId());

        $kindRows = $this->db()->fetchAllAssociative(
            'SELECT kind, -SUM(amount) AS spent FROM credit_entry'
                . ' WHERE workspace_id = ? AND user_id = ? AND amount < 0 AND created_at >= ?'
                . ' GROUP BY kind ORDER BY spent DESC',
            [$wsBytes, $userBytes, $windowStart->format('Y-m-d H:i:s')],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING],
        );

        $kinds = [];
        $spentCycle = 0.0;
        foreach ($kindRows as $row) {
            $amount = round((float) $row['spent'], 6);
            if ($amount <= 0.0) {
                continue;
            }
            $spentCycle = round($spentCycle + $amount, 6);
            $kinds[] = [
                'kind' => (string) $row['kind'],
                'amount' => $amount,
            ];
        }

        $todayStart = new DateTimeImmutable('today');
        $spentToday = round((float) $this->db()->fetchOne(
            'SELECT COALESCE(-SUM(amount), 0) FROM credit_entry'
                . ' WHERE workspace_id = ? AND user_id = ? AND amount < 0 AND created_at >= ?',
            [$wsBytes, $userBytes, $todayStart->format('Y-m-d H:i:s')],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING],
        ), 6);

        $recentRows = $this->db()->fetchAllAssociative(
            'SELECT id, kind, -amount AS spent, created_at FROM credit_entry'
                . ' WHERE workspace_id = ? AND user_id = ? AND amount < 0'
                . ' ORDER BY created_at DESC LIMIT 12',
            [$wsBytes, $userBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        $recent = [];
        foreach ($recentRows as $row) {
            $recent[] = [
                'id' => \Ramsey\Uuid\Uuid::fromBytes($row['id'])->toString(),
                'kind' => (string) $row['kind'],
                'amount' => round((float) $row['spent'], 6),
                'created_at' => (new DateTimeImmutable((string) $row['created_at']))->getTimestamp(),
            ];
        }

        $effectiveCap = $this->effectiveCapOf($workspace, $user->getId());
        $cap = $effectiveCap['cap'] ?? null;
        $capSource = $effectiveCap['source'] ?? null;
        $capLeft = $cap === null ? null : round(max(0.0, $cap - $spentCycle), 6);
        $capPct = $cap === null
            ? null
            : ($cap <= 0.0 ? ($spentCycle > 0.0 ? 100.0 : 0.0) : round(min(100.0, ($spentCycle / $cap) * 100), 1));

        $plan = round($balance['plan'], 6);
        $planLeft = round($balance['included'], 6);
        $planUsed = round(max(0.0, $plan - $planLeft), 6);
        $planPct = $plan > 0.0 ? round(min(100.0, ($planUsed / $plan) * 100), 1) : 0.0;
        $mySharePct = $plan > 0.0 ? round(min($planPct, ($spentCycle / $plan) * 100), 1) : 0.0;
        $added = round(max(0.0, $balance['added']), 6);
        $allocated = round(max(0.0, $balance['allocated']), 6);
        $available = round(max(0.0, $balance['available']), 6);
        $negative = $balance['available'] < 0.0 ? round(abs($balance['available']), 6) : 0.0;

        return [
            'cycle' => [
                'started_at' => $windowStart->getTimestamp(),
                'renews_at' => $balance['renews_at'],
                'days_elapsed' => $daysElapsed,
                'days_total' => $daysTotal,
                'pace_pct' => $pacePct,
            ],
            'me' => [
                'spent_cycle' => $spentCycle,
                'spent_today' => $spentToday,
                'cap' => $cap,
                'cap_source' => $capSource,
                'cap_left' => $capLeft,
                'cap_pct' => $capPct,
                'kinds' => $kinds,
                'recent' => $recent,
            ],
            'company' => [
                'plan' => $plan,
                'plan_used' => $planUsed,
                'plan_left' => $planLeft,
                'plan_pct' => $planPct,
                'my_share_pct' => $mySharePct,
                'added' => $added,
                'allocated' => $allocated,
                'available' => $available,
                'negative' => $negative,
            ],
        ];
    }

    /**
     * Lightweight, privacy-safe status snapshot for the active shell banner (`GET /api/account`).
     * Never exposes other members' usage, emails, or pricing.
     *
     * @return array{state:'ok'|'low'|'exhausted'|'cap_exhausted'|'no_subscription',available:float,renews_at:?int,cap:?float,cap_left:?float}
     */
    public function statusFor(WorkspaceEntity $workspace, UserEntity $user): array
    {
        if ($workspace->getEntitledSubscription() === null) {
            return [
                'state' => 'no_subscription',
                'available' => 0.0,
                'renews_at' => null,
                'cap' => null,
                'cap_left' => null,
            ];
        }

        $balance = $this->balance($workspace);
        $available = round(max(0.0, $balance['available']), 6);
        $cap = $this->capOf($workspace, $user->getId());
        $capLeft = $cap === null ? null : round(max(0.0, $cap - $this->spentBy($workspace, $user->getId())), 6);

        if ($balance['available'] <= 0.0) {
            $state = 'exhausted';
        } elseif ($cap !== null && $capLeft <= 0.0) {
            $state = 'cap_exhausted';
        } elseif ($balance['plan'] > 0.0 && $balance['available'] < 0.15 * $balance['plan']) {
            $state = 'low';
        } else {
            $state = 'ok';
        }

        return [
            'state' => $state,
            'available' => $available,
            'renews_at' => $balance['renews_at'],
            'cap' => $cap,
            'cap_left' => $capLeft,
        ];
    }

    /**
     * Complete operator-grade credit & consumption snapshot for the Super-Admin workspace cockpit.
     *
     * @return array{
     *     balance: array{available:float,plan:float,plan_used:float,plan_left:float,plan_pct:float,added:float,allocated:float,negative:float,renews_at:?int},
     *     cycle: array{started_at:int,renews_at:?int,days_elapsed:int,days_total:int,pace_pct:?float},
     *     spent_cycle_total: float,
     *     spent_today: float,
     *     added_cycle: float,
     *     kinds: list<array{kind:string,amount:float}>,
     *     by_member: list<array{id:?string,name:?string,email:?string,total:float,kinds:array<string,float>}>,
     *     caps: array<string,float>,
     *     ledger: list<array{id:string,kind:string,amount:float,reference:?string,user_id:?string,user_name:?string,user_email:?string,created_at:int}>
     * }
     */
    public function adminSummary(WorkspaceEntity $workspace): array
    {
        $now = new DateTimeImmutable();
        $balance = $this->balance($workspace);
        $subscription = $workspace->getEntitledSubscription();
        $windowEnd = $subscription?->usageWindowEnd();
        $windowStart = $this->windowStart($workspace);

        if ($windowEnd !== null) {
            $cycleSeconds = max(1, $windowEnd->getTimestamp() - $windowStart->getTimestamp());
            $elapsedSeconds = max(0, min($cycleSeconds, $now->getTimestamp() - $windowStart->getTimestamp()));
            $daysTotal = max(1, (int) round($cycleSeconds / 86400));
            $daysElapsed = max(1, min($daysTotal, (int) floor($elapsedSeconds / 86400) + 1));
            $pacePct = round(($elapsedSeconds / $cycleSeconds) * 100, 1);
        } else {
            $daysTotal = 30;
            $daysElapsed = 30;
            $pacePct = null;
        }

        $wsBytes = $this->bytes($workspace->getId());

        $kindRows = $this->db()->fetchAllAssociative(
            'SELECT kind, -SUM(amount) AS spent FROM credit_entry'
                . ' WHERE workspace_id = ? AND amount < 0 AND created_at >= ?'
                . ' GROUP BY kind ORDER BY spent DESC',
            [$wsBytes, $windowStart->format('Y-m-d H:i:s')],
            [ParameterType::BINARY, ParameterType::STRING],
        );

        $kinds = [];
        $spentCycleTotal = 0.0;
        foreach ($kindRows as $row) {
            $amount = round((float) $row['spent'], 6);
            if ($amount <= 0.0) {
                continue;
            }
            $spentCycleTotal = round($spentCycleTotal + $amount, 6);
            $kinds[] = [
                'kind' => (string) $row['kind'],
                'amount' => $amount,
            ];
        }

        $todayStart = new DateTimeImmutable('today');
        $spentToday = round((float) $this->db()->fetchOne(
            'SELECT COALESCE(-SUM(amount), 0) FROM credit_entry'
                . ' WHERE workspace_id = ? AND amount < 0 AND created_at >= ?',
            [$wsBytes, $todayStart->format('Y-m-d H:i:s')],
            [ParameterType::BINARY, ParameterType::STRING],
        ), 6);

        $addedCycle = round((float) $this->db()->fetchOne(
            'SELECT COALESCE(SUM(amount), 0) FROM credit_entry'
                . ' WHERE workspace_id = ? AND amount > 0 AND created_at >= ?',
            [$wsBytes, $windowStart->format('Y-m-d H:i:s')],
            [ParameterType::BINARY, ParameterType::STRING],
        ), 6);

        $ledgerRows = $this->db()->fetchAllAssociative(
            'SELECT e.id, e.kind, e.amount, e.adjustment_receipt, e.reference, e.user_id, e.created_at, u.first_name, u.last_name, u.email'
                . ' FROM credit_entry e LEFT JOIN user u ON u.id = e.user_id'
                . ' WHERE e.workspace_id = ? ORDER BY e.created_at DESC, e.id DESC LIMIT 30',
            [$wsBytes],
            [ParameterType::BINARY],
        );

        $ledger = [];
        foreach ($ledgerRows as $row) {
            $uid = $row['user_id'] === null ? null : \Ramsey\Uuid\Uuid::fromBytes($row['user_id'])->toString();
            $ledger[] = [
                'receipt' => $row['adjustment_receipt'] === null ? null : json_decode($row['adjustment_receipt'], true, 512, JSON_THROW_ON_ERROR),
                'id' => \Ramsey\Uuid\Uuid::fromBytes($row['id'])->toString(),
                'kind' => (string) $row['kind'],
                'amount' => round((float) $row['amount'], 6),
                'reference' => $row['reference'] !== null ? (string) $row['reference'] : null,
                'user_id' => $uid,
                'user_name' => $uid === null ? null : (trim(((string) $row['first_name']) . ' ' . ((string) $row['last_name'])) ?: null),
                'user_email' => $row['email'] !== null ? (string) $row['email'] : null,
                'created_at' => (new DateTimeImmutable((string) $row['created_at']))->getTimestamp(),
            ];
        }

        $plan = round($balance['plan'], 6);
        $planLeft = round($balance['included'], 6);
        $planUsed = round(max(0.0, $plan - $planLeft), 6);
        $planPct = $plan > 0.0 ? round(min(100.0, ($planUsed / $plan) * 100), 1) : 0.0;

        return [
            'balance' => [
                'available' => round(max(0.0, $balance['available']), 6),
                'plan' => $plan,
                'plan_used' => $planUsed,
                'plan_left' => $planLeft,
                'plan_pct' => $planPct,
                'added' => round(max(0.0, $balance['added']), 6),
                'allocated' => round(max(0.0, $balance['allocated']), 6),
                'negative' => $balance['available'] < 0.0 ? round(abs($balance['available']), 6) : 0.0,
                'renews_at' => $balance['renews_at'],
            ],
            'cycle' => [
                'started_at' => $windowStart->getTimestamp(),
                'renews_at' => $balance['renews_at'],
                'days_elapsed' => $daysElapsed,
                'days_total' => $daysTotal,
                'pace_pct' => $pacePct,
            ],
            'spent_cycle_total' => $spentCycleTotal,
            'spent_today' => $spentToday,
            'added_cycle' => $addedCycle,
            'kinds' => $kinds,
            'by_member' => $this->spent($workspace),
            'caps' => $this->caps($workspace),
            'default_learner_cap' => $this->defaultLearnerCap($workspace),
            'ledger' => $ledger,
        ];
    }

    /**
     * Owner-safe credit overview + recent credit movements for `/app/billing`.
     * Exposes clear human details for grants (admin adjustment reason / top-up) while hiding
     * raw internal AI model/provider strings and internal voice UUIDs on debit rows.
     *
     * @return array{
     *     cycle: array{started_at:int,renews_at:?int,days_elapsed:int,days_total:int,pace_pct:?float},
     *     plan_used: float,
     *     plan_pct: float,
     *     spent_cycle_total: float,
     *     spent_today: float,
     *     added_cycle: float,
     *     kinds: list<array{kind:string,amount:float}>,
     *     ledger: list<array{id:string,kind:string,amount:float,note:?string,actor:?string,created_at:int}>
     * }
     */
    public function ownerOverview(WorkspaceEntity $workspace, int $ledgerLimit = 20): array
    {
        $summary = $this->adminSummary($workspace);
        $safeLedger = [];
        foreach (array_slice($summary['ledger'], 0, max(1, min(50, $ledgerLimit))) as $entry) {
            $isGrant = $entry['amount'] > 0.0;
            $note = null;
            if ($isGrant && $entry['kind'] === 'admin_adjustment' && $entry['reference'] !== null && trim($entry['reference']) !== '') {
                $note = $entry['reference'];
            }
            $safeLedger[] = [
                'id' => $entry['id'],
                'kind' => $entry['kind'],
                'amount' => $entry['amount'],
                'note' => $note,
                'actor' => $isGrant
                    ? ($entry['kind'] === 'admin_adjustment' ? 'Support DemoBox' : ($entry['user_name'] ?: null))
                    : ($entry['user_name'] ?: $entry['user_email'] ?: null),
                'created_at' => $entry['created_at'],
            ];
        }

        return [
            'cycle' => $summary['cycle'],
            'plan_used' => $summary['balance']['plan_used'],
            'plan_pct' => $summary['balance']['plan_pct'],
            'spent_cycle_total' => $summary['spent_cycle_total'],
            'spent_today' => $summary['spent_today'],
            'added_cycle' => $summary['added_cycle'],
            'kinds' => $summary['kinds'],
            'ledger' => $safeLedger,
        ];
    }

    /**
     * Refuses before the action starts when nothing covers it. Without an estimate (a chat answer, whose price is
     * known only at the end), any credit left lets it start, as in Avatawork, and what it costs past the balance is a
     * debt (consume). An estimate of 0 is free by choice.
     */
    public function assertCanConsume(WorkspaceEntity $workspace, ?float $estimate = null, ?Id $member = null): void
    {
        if ($estimate !== null && $estimate <= 0) {
            return;
        }
        $available = $this->balance($workspace)['available'];
        if ($estimate === null ? $available <= 0 : round($available - $estimate, 6) < 0) {
            throw new InsufficientCreditsException($estimate ?? 0.0, max(0.0, $available));
        }
        // The cap the owner set for this member, over the same 30 days as the plan's credits (PR 4b).
        $cap = $member === null ? null : $this->capOf($workspace, $member);
        if ($cap !== null) {
            $left = $cap - $this->spentBy($workspace, $member);
            if ($estimate === null ? $left <= 0 : round($left - $estimate, 6) < 0) {
                throw new InsufficientCreditsException($estimate ?? 0.0, max(0.0, $left), true);
            }
        }
    }

    /**
     * The caps of the company's members.
     *
     * @return array<string,float> user id => credits over 30 days
     */
    public function caps(WorkspaceEntity $workspace): array
    {
        $caps = [];
        foreach ($this->db()->fetchAllAssociative('SELECT user_id, cap FROM member_credit_cap WHERE workspace_id = ?', [$this->bytes($workspace->getId())], [ParameterType::BINARY]) as $row) {
            $caps[\Ramsey\Uuid\Uuid::fromBytes($row['user_id'])->toString()] = (float) $row['cap'];
        }

        return $caps;
    }

    /**
     * Effective 30-day credit cap of a member:
     * 1. Explicit individual override in `member_credit_cap` (if any).
     * 2. Otherwise, if the member's real workspace role is `learner`, the company's `default_learner_cap`.
     *
     * @return array{cap:float,source:'individual'|'default_learner'}|null
     */
    public function effectiveCapOf(WorkspaceEntity $workspace, Id $member): ?array
    {
        $individual = $this->db()->fetchOne(
            'SELECT cap FROM member_credit_cap WHERE workspace_id = ? AND user_id = ?',
            [$this->bytes($workspace->getId()), $this->bytes($member)],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        if ($individual !== false) {
            return ['cap' => (float) $individual, 'source' => 'individual'];
        }

        if ((string) $workspace->getOwner()->getId()->getValue() === (string) $member->getValue()) {
            return null;
        }

        $defaultLearner = $this->defaultLearnerCap($workspace);
        if ($defaultLearner === null) {
            return null;
        }

        $role = $this->db()->fetchOne(
            'SELECT role FROM workspace_membership WHERE workspace_id = ? AND user_id = ? AND status = \'active\' LIMIT 1',
            [$this->bytes($workspace->getId()), $this->bytes($member)],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        if ($role === 'learner') {
            return ['cap' => $defaultLearner, 'source' => 'default_learner'];
        }

        return null;
    }

    /** The effective cap of a member over 30 days, null when none. */
    public function capOf(WorkspaceEntity $workspace, Id $member): ?float
    {
        $effective = $this->effectiveCapOf($workspace, $member);

        return $effective === null ? null : $effective['cap'];
    }

    /** Optional default 30-day credit cap applied to every learner without an individual override. */
    public function defaultLearnerCap(WorkspaceEntity $workspace): ?float
    {
        $val = $this->db()->fetchOne(
            'SELECT default_learner_cap FROM workspace_credit WHERE workspace_id = ?',
            [$this->bytes($workspace->getId())],
            [ParameterType::BINARY],
        );

        return ($val === false || $val === null) ? null : (float) $val;
    }

    /** Sets or clears the company's default 30-day credit cap for learners. */
    public function setDefaultLearnerCap(WorkspaceEntity $workspace, ?float $cap): void
    {
        $ws = $this->bytes($workspace->getId());
        $this->db()->executeStatement(
            'INSERT INTO workspace_credit (workspace_id, default_learner_cap) VALUES (?, ?) ON DUPLICATE KEY UPDATE default_learner_cap = VALUES(default_learner_cap)',
            [$ws, $cap === null ? null : $this->decimal(max(0.0, $cap))],
            [ParameterType::BINARY, $cap === null ? ParameterType::NULL : ParameterType::STRING],
        );
    }

    /**
     * Sets the caps of the members, as the owner typed them: null takes a cap away.
     *
     * @param array<string,?float> $caps user id => credits over 30 days
     */
    public function setCaps(WorkspaceEntity $workspace, array $caps): void
    {
        $ws = $this->bytes($workspace->getId());
        foreach ($caps as $user => $cap) {
            $id = \Ramsey\Uuid\Uuid::fromString($user)->getBytes();
            if ($cap === null) {
                $this->db()->executeStatement('DELETE FROM member_credit_cap WHERE workspace_id = ? AND user_id = ?', [$ws, $id], [ParameterType::BINARY, ParameterType::BINARY]);
            } else {
                $this->db()->executeStatement(
                    'INSERT INTO member_credit_cap (workspace_id, user_id, cap) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE cap = VALUES(cap)',
                    [$ws, $id, $this->decimal(max(0.0, $cap))],
                    [ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING],
                );
            }
        }
    }

    private function spentBy(WorkspaceEntity $workspace, Id $member): float
    {
        return (float) $this->db()->fetchOne(
            'SELECT COALESCE(-SUM(amount), 0) FROM credit_entry WHERE workspace_id = ? AND user_id = ? AND amount < 0 AND created_at >= ?',
            [$this->bytes($workspace->getId()), $this->bytes($member), $this->windowStart($workspace)->format('Y-m-d H:i:s')],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING],
        );
    }

    /** When the current 30 days began: the plan's credits came back then. */
    private function windowStart(WorkspaceEntity $workspace): DateTimeImmutable
    {
        $end = $workspace->getEntitledSubscription()?->usageWindowEnd();

        return $end === null ? new DateTimeImmutable('-30 days') : $end->modify('-30 days');
    }

    /** Puts the estimate of a long action aside. Refused, and nothing reserved, when it is not covered. */
    public function reserve(WorkspaceEntity $workspace, float $estimate): void
    {
        $this->positive($estimate);
        $this->locked($workspace, function (array $row, array $state) use ($estimate): array {
            if (round($state['available'] - $estimate, 6) < 0) {
                throw new InsufficientCreditsException($estimate, max(0.0, $state['available']));
            }
            $row['allocated'] = (float) $row['allocated'] + $estimate;

            return $row;
        });
    }

    /** Gives a reservation back, all of it: the action failed on our side. */
    public function release(WorkspaceEntity $workspace, float $reserved): void
    {
        if ($reserved <= 0) {
            return;
        }
        $this->locked($workspace, static function (array $row) use ($reserved): array {
            $row['allocated'] = max(0.0, (float) $row['allocated'] - $reserved);

            return $row;
        });
    }

    /**
     * Takes the real price of an action, the plan's credits first, then the added credits, and journals it. With a
     * reservation, it is given back in the same transaction. The price is never refused here: the check came before.
     */
    public function consume(
        WorkspaceEntity $workspace,
        ?UserEntity $user,
        string $kind,
        float $cost,
        ?string $reference = null,
        float $reserved = 0.0,
    ): void {
        if ($cost < 0 || !is_finite($cost)) {
            throw new InvalidArgumentException('A price is finite and never negative.');
        }
        $low = null;
        $exhausted = null;
        $this->locked($workspace, function (array $row, array $state) use ($workspace, $user, $kind, $cost, $reference, $reserved, &$low, &$exhausted): array {
            $row['allocated'] = max(0.0, (float) $row['allocated'] - max(0.0, $reserved));
            if ($cost <= 0) {
                return $row;
            }
            $before = $state['available'] + $reserved;
            $after = $before - $cost;
            // Under 20 % of what the plan gives: the debit that crosses the line tells the owner, once.
            $line = 0.2 * $state['plan'];
            if ($line > 0 && $before >= $line && $after < $line && $after > 0.0) {
                $low = [max(0.0, $after), $state['renews_at']];
            }
            // Crossing zero: notify the owner immediately (in-app bell + e-mail) so they know before users hit walls.
            if ($before > 0.0 && $after <= 0.0) {
                $exhausted = [$state['renews_at']];
            }
            $fromPlan = min($cost, $state['included']);
            $row['plan_used'] = (float) $row['plan_used'] + $fromPlan;
            // Past the balance, a debt that blocks until paid; written off, answers started at once on a last cent were free.
            $row['credits'] = (float) $row['credits'] - ($cost - $fromPlan);
            $this->journal($workspace, $user, $kind, -$cost, $reference);

            return $row;
        });
        if ($exhausted !== null) {
            try {
                $this->tellExhausted($workspace, ...$exhausted);
            } catch (\Throwable) {
                // Best-effort notification never blocks or fails a credit charge.
            }
        } elseif ($low !== null) {
            // After the transaction, at once: a shutdown function would only run when a CLI or a test process ends.
            try {
                $this->tellLow($workspace, ...$low);
            } catch (\Throwable) {
                // Best-effort low-credit notification never blocks or fails a credit charge.
            }
        }
    }

    /** The e-mail + in-app bell alert to the owner when credit falls under 20 % of the plan's. */
    private function tellLow(WorkspaceEntity $workspace, float $available, ?int $renewsAt): void
    {
        if ($this->container === null) {
            return;
        }
        $formatted = number_format(floor($available), 0, ',', ' ');
        $this->notifyOwnerBell(
            $workspace,
            'credits_low',
            $formatted,
            $renewsAt === null ? null : date('Y-m-d', $renewsAt),
        );
        $this->container->get(EmailService::class)->sendTemplate(
            (string) $workspace->getOwner()->getEmail()?->value,
            '@emails/credits-low.twig',
            [
                'workspace_name' => $workspace->getName()->value,
                'available' => $formatted,
                'renews_at' => $renewsAt === null ? '' : date('d/m/Y', $renewsAt),
                'recharge_url' => $this->container->get(CanonicalPublicUrl::class)->forPath('/app/billing'),
            ],
        );
    }

    /** The e-mail + in-app bell alert to the owner when credit reaches zero. */
    private function tellExhausted(WorkspaceEntity $workspace, ?int $renewsAt): void
    {
        if ($this->container === null) {
            return;
        }
        $this->notifyOwnerBell(
            $workspace,
            'credits_exhausted',
            $workspace->getName()->value,
            $renewsAt === null ? null : date('Y-m-d', $renewsAt),
        );
        $this->container->get(EmailService::class)->sendTemplate(
            (string) $workspace->getOwner()->getEmail()?->value,
            '@emails/credits-low.twig',
            [
                'workspace_name' => $workspace->getName()->value,
                'available' => '0',
                'renews_at' => $renewsAt === null ? '' : date('d/m/Y', $renewsAt),
                'recharge_url' => $this->container->get(CanonicalPublicUrl::class)->forPath('/app/billing'),
            ],
        );
    }

    private function notifyOwnerBell(WorkspaceEntity $workspace, string $kind, string $title, ?string $body = null): void
    {
        if ($this->container === null) {
            return;
        }
        try {
            $this->container->get(Notifications::class)->notify(
                $workspace->getOwner()->getId()->getValue()->toString(),
                $workspace->getId()->getValue()->toString(),
                $kind,
                $title,
                '/app/billing',
                $body,
            );
        } catch (\Throwable) {
            // Never fail a debit on a bell write.
        }
    }

    /** Adds credits that do not expire: a pack, any amount bought, minutes converted, a restitution. */
    public function grant(WorkspaceEntity $workspace, float $credits, string $kind, ?string $reference = null, ?UserEntity $user = null, ?string $operation = null): bool
    {
        $this->positive($credits);
        $applied = false;
        $this->locked($workspace, function (array $row) use ($workspace, $credits, $kind, $reference, $user, $operation, &$applied): array {
            $entry = null;
            if ($operation !== null) {
                // The workspace lock serializes duplicate submissions, including concurrent retries.
                $entry = \Ramsey\Uuid\Uuid::uuid5($workspace->getId()->getValue(), json_encode([
                    $kind, $user?->getId()->getValue()->toString(), $this->decimal($credits), $operation,
                ], JSON_THROW_ON_ERROR))->getBytes();
                if ($this->db()->fetchOne('SELECT 1 FROM credit_entry WHERE id = ? FOR UPDATE', [$entry], [ParameterType::BINARY])) {
                    return $row;
                }
            }
            $applied = true;
            $row['credits'] = (float) $row['credits'] + $credits;
            $this->journal($workspace, $user, $kind, $credits, $reference, $entry);
            if ($kind === 'admin_adjustment' && $entry !== null) {
                [$operationId, $reason] = array_pad(explode('/', $operation, 2), 2, $reference);
                $receipt = [
                    'operation' => $operationId,
                    'reason' => $reason,
                    'before' => $this->decimal((float) $row['credits'] - $credits),
                    'after' => $this->decimal((float) $row['credits']),
                ];
                $this->db()->executeStatement(
                    'UPDATE credit_entry SET adjustment_receipt = ? WHERE id = ?',
                    [json_encode($receipt, JSON_THROW_ON_ERROR), $entry],
                    [ParameterType::STRING, ParameterType::BINARY]
                );
            }

            return $row;
        });

        return $applied;
    }

    /**
     * @param callable(array<string,mixed>,array{included:float,plan:float,added:float,allocated:float,available:float,renews_at:?int}):array<string,mixed> $change
     */
    private function locked(WorkspaceEntity $workspace, callable $change): void
    {
        $ws = $this->bytes($workspace->getId());
        $subscription = $workspace->getEntitledSubscription();
        $db = $this->db();
        $db->transactional(function (Connection $db) use ($ws, $subscription, $change): void {
            $row = $db->fetchAssociative(
                'SELECT plan_used, window_end, credits, allocated FROM workspace_credit WHERE workspace_id = ? FOR UPDATE',
                [$ws],
                [ParameterType::BINARY],
            );
            if ($row === false) {
                $db->executeStatement('INSERT IGNORE INTO workspace_credit (workspace_id) VALUES (?)', [$ws], [ParameterType::BINARY]);
                $row = $db->fetchAssociative(
                    'SELECT plan_used, window_end, credits, allocated FROM workspace_credit WHERE workspace_id = ? FOR UPDATE',
                    [$ws],
                    [ParameterType::BINARY],
                );
            }
            $state = $this->state($subscription, $row);
            $row = $change($this->renewed($subscription, $row), $state);
            $db->executeStatement(
                'UPDATE workspace_credit SET plan_used = ?, window_end = ?, credits = ?, allocated = ? WHERE workspace_id = ?',
                [$this->decimal($row['plan_used']), $row['window_end'], $this->decimal($row['credits']), $this->decimal($row['allocated']), $ws],
                [ParameterType::STRING, $row['window_end'] === null ? ParameterType::NULL : ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY],
            );
        });
    }

    /**
     * The row as of the current 30-day window: a new window puts the plan's credits back to full, less a debt left by
     * the last one, paid with them once (left in `credits`, it would cut every window after).
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function renewed(?SubscriptionEntity $subscription, array $row): array
    {
        $end = $subscription?->usageWindowEnd()->format('Y-m-d H:i:s');
        if ($end !== null && $row['window_end'] !== $end) {
            $paid = min(self::planCredits($subscription), max(0.0, -(float) $row['credits']));
            $row['plan_used'] = $paid;
            $row['credits'] = (float) $row['credits'] + $paid;
            $row['window_end'] = $end;
        }

        return $row;
    }

    /**
     * @param array<string,mixed> $row
     * @return array{included:float,plan:float,added:float,allocated:float,available:float,renews_at:?int}
     */
    private function state(?SubscriptionEntity $subscription, array $row): array
    {
        $row = $this->renewed($subscription, $row);
        $plan = self::planCredits($subscription);
        $included = max(0.0, $plan - (float) $row['plan_used']);
        // Without an active subscription the added credits are kept, but locked, as in Avatawork.
        $added = $subscription === null ? min(0.0, (float) $row['credits']) : (float) $row['credits'];
        $allocated = (float) $row['allocated'];

        return [
            'included' => $included,
            'plan' => $plan,
            'added' => (float) $row['credits'],
            'allocated' => $allocated,
            'available' => $included + $added - $allocated,
            'renews_at' => $subscription?->usageWindowEnd()->getTimestamp(),
        ];
    }

    /** What the plan gives every 30 days: per Creator seat and per Learner seat, set by the founder. */
    public static function planCredits(?SubscriptionEntity $subscription): float
    {
        if ($subscription === null) {
            return 0.0;
        }
        $plan = $subscription->getPlan();

        return (float) (($subscription->seatsOf(true) ?? 1) * $plan->getCreatorCredits()
            + ($subscription->seatsOf(false) ?? 0) * $plan->getLearnerCredits());
    }

    private function journal(WorkspaceEntity $workspace, ?UserEntity $user, string $kind, float $amount, ?string $reference, ?string $entry = null): void
    {
        $this->db()->executeStatement(
            'INSERT INTO credit_entry (id, workspace_id, user_id, kind, reference, amount, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $entry ?? (new Id())->getValue()->getBytes(),
                $this->bytes($workspace->getId()),
                $user === null ? null : $this->bytes($user->getId()),
                $kind,
                $reference,
                $this->decimal($amount),
                (new DateTimeImmutable())->format('Y-m-d H:i:s'),
            ],
            [ParameterType::BINARY, ParameterType::BINARY, $user === null ? ParameterType::NULL : ParameterType::BINARY, ParameterType::STRING, $reference === null ? ParameterType::NULL : ParameterType::STRING, ParameterType::STRING, ParameterType::STRING],
        );
    }

    private function positive(float $value): void
    {
        if ($value <= 0 || !is_finite($value)) {
            throw new InvalidArgumentException('An amount of credits is finite and positive.');
        }
    }

    private function decimal(mixed $value): string
    {
        return number_format((float) $value, 6, '.', '');
    }

    /**
     * What a film was debited, one amount per passage of the studio (a scenario, its corrections, its making).
     *
     * @return list<float>
     */
    public function filmDebits(WorkspaceEntity $workspace, string $film): array
    {
        return array_map(static fn(mixed $amount): float => -(float) $amount, $this->db()->fetchFirstColumn(
            "SELECT amount FROM credit_entry WHERE workspace_id = ? AND kind = 'film' AND reference = ? AND amount < 0 ORDER BY created_at",
            [$this->bytes($workspace->getId()), $film],
        ));
    }

    private function bytes(Id $id): string
    {
        return $id->getValue()->getBytes();
    }

    private function db(): Connection
    {
        return $this->em->getConnection();
    }
}
