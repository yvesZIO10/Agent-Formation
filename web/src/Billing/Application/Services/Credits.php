<?php

declare(strict_types=1);

namespace Billing\Application\Services;

use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Exceptions\InsufficientCreditsException;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Presentation\Security\CanonicalPublicUrl;
use Psr\Container\ContainerInterface;
use Shared\Infrastructure\Email\EmailService;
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
 *  - Nothing covers it: refused before it starts. The negative balance is an option, and blocks until the debt is paid.
 *
 * Every change runs in one transaction on the locked row of the company (SELECT … FOR UPDATE): two debits at once never
 * read the same balance. Every debit and every addition is journaled in `credit_entry`, with who spent it.
 */
class Credits
{
    private bool $allowNegative;

    public function __construct(
        private EntityManagerInterface $em,
        #[Inject('option.billing.negative_balance_enabled')]
        mixed $allowNegative = null,
        // Read when needed: the e-mails are paid in credits, so the mailer needs this service first.
        private ?ContainerInterface $container = null,
    ) {
        $this->allowNegative = (bool) $allowNegative;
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
        $end = $workspace->getEntitledSubscription()?->usageWindowEnd();
        $since = $end === null ? new DateTimeImmutable('-30 days') : $end->modify('-30 days');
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
     * Refuses before the action starts when nothing covers it. Without an estimate (a chat answer, whose price is
     * known only at the end), any credit left lets it start, as in Avatawork. An estimate of 0 is free by choice.
     */
    public function assertCanConsume(WorkspaceEntity $workspace, ?float $estimate = null): void
    {
        if ($estimate !== null && $estimate <= 0) {
            return;
        }
        $available = $this->balance($workspace)['available'];
        if ($estimate === null ? $available <= 0 : round($available - $estimate, 6) < 0) {
            throw new InsufficientCreditsException($estimate ?? 0.0, max(0.0, $available));
        }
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
        $this->locked($workspace, function (array $row, array $state) use ($workspace, $user, $kind, $cost, $reference, $reserved, &$low): array {
            $row['allocated'] = max(0.0, (float) $row['allocated'] - max(0.0, $reserved));
            if ($cost <= 0) {
                return $row;
            }
            // Under 20 % of what the plan gives: the debit that crosses the line tells the owner, once.
            $line = 0.2 * $state['plan'];
            $after = $state['available'] + $reserved - $cost;
            if ($line > 0 && $state['available'] + $reserved >= $line && $after < $line) {
                $low = [max(0.0, $after), $state['renews_at']];
            }
            $fromPlan = min($cost, $state['included']);
            $row['plan_used'] = (float) $row['plan_used'] + $fromPlan;
            $credits = (float) $row['credits'] - ($cost - $fromPlan);
            $row['credits'] = $credits < 0 && !$this->allowNegative ? min(0.0, (float) $row['credits']) : $credits;
            $this->journal($workspace, $user, $kind, -$cost, $reference);

            return $row;
        });
        if ($low !== null) {
            $this->tellLow($workspace, ...$low);
        }
    }

    /** The e-mail to the owner when the credit falls under 20 % of the plan's (crédit unifié, PR 4). */
    private function tellLow(WorkspaceEntity $workspace, float $available, ?int $renewsAt): void
    {
        if ($this->container === null) {
            return;
        }
        $this->container->get(EmailService::class)->sendTemplate(
            (string) $workspace->getOwner()->getEmail()?->value,
            '@emails/credits-low.twig',
            [
                'workspace_name' => $workspace->getName()->value,
                'available' => number_format(floor($available), 0, ',', ' '),
                'renews_at' => $renewsAt === null ? '' : date('d/m/Y', $renewsAt),
                'recharge_url' => $this->container->get(CanonicalPublicUrl::class)->forPath('/app/billing'),
            ],
        );
    }

    /** Adds credits that do not expire: a pack, any amount bought, minutes converted, a restitution. */
    public function grant(WorkspaceEntity $workspace, float $credits, string $kind, ?string $reference = null, ?UserEntity $user = null): void
    {
        $this->positive($credits);
        $this->locked($workspace, function (array $row) use ($workspace, $credits, $kind, $reference, $user): array {
            $row['credits'] = (float) $row['credits'] + $credits;
            $this->journal($workspace, $user, $kind, $credits, $reference);

            return $row;
        });
    }

    /**
     * @param callable(array<string,mixed>,array{included:float,plan:float,added:float,allocated:float,available:float,renews_at:?int}):array<string,mixed> $change
     */
    private function locked(WorkspaceEntity $workspace, callable $change): void
    {
        $ws = $this->bytes($workspace->getId());
        $subscription = $workspace->getEntitledSubscription();
        $db = $this->db();
        $db->executeStatement('INSERT IGNORE INTO workspace_credit (workspace_id) VALUES (?)', [$ws], [ParameterType::BINARY]);
        $db->transactional(function (Connection $db) use ($ws, $subscription, $change): void {
            $row = $db->fetchAssociative(
                'SELECT plan_used, window_end, credits, allocated FROM workspace_credit WHERE workspace_id = ? FOR UPDATE',
                [$ws],
                [ParameterType::BINARY],
            );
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
     * The row as of the current 30-day window: a new window puts the plan's credits back to full.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function renewed(?SubscriptionEntity $subscription, array $row): array
    {
        $end = $subscription?->usageWindowEnd()->format('Y-m-d H:i:s');
        if ($end !== null && $row['window_end'] !== $end) {
            $row['plan_used'] = 0.0;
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

    private function journal(WorkspaceEntity $workspace, ?UserEntity $user, string $kind, float $amount, ?string $reference): void
    {
        $this->db()->executeStatement(
            'INSERT INTO credit_entry (id, workspace_id, user_id, kind, reference, amount, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                (new Id())->getValue()->getBytes(),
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

    private function bytes(Id $id): string
    {
        return $id->getValue()->getBytes();
    }

    private function db(): Connection
    {
        return $this->em->getConnection();
    }
}
