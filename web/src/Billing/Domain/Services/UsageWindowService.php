<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use Billing\Domain\Entities\AbstractPlanSuperclass;
use DateTimeImmutable;
use DomainException;
use Easy\Container\Attributes\Inject;
use Workspace\Domain\Entities\WorkspaceEntity;

class UsageWindowService
{
    private const HOURS_PER_MONTH = 30 * 24;

    public function __construct(
        #[Inject('option.billing.session_hours')]
        private int $sessionHours = 6,
    ) {
    }

    public function capCredits(
        AbstractPlanSuperclass $plan,
        ?int $sessionHours = null
    ): ?float {
        $hours = $sessionHours ?? $this->sessionHours;
        $this->assertValidSessionHours($hours);

        $monthlyCredits = $plan->getCreditCount()->value;

        if ($monthlyCredits === null) {
            return null;
        }

        $cap = (int) floor((float) $monthlyCredits * $hours / self::HOURS_PER_MONTH);

        return max(1, $cap);
    }

    public function capCreditsForWorkspace(
        WorkspaceEntity $workspace,
        ?int $sessionHours = null
    ): ?float {
        $subscription = $workspace->getSubscription();

        if (!$subscription) {
            return null;
        }

        return $this->capCredits($subscription->getPlan(), $sessionHours);
    }

    public function isSessionCapReached(WorkspaceEntity $workspace): bool
    {
        $remaining = $this->remainingCreditsForWorkspace($workspace);

        return $remaining !== null && $remaining <= 0;
    }

    public function remainingCreditsForWorkspace(
        WorkspaceEntity $workspace,
        ?int $sessionHours = null
    ): ?float {
        $cap = $this->capCreditsForWorkspace($workspace, $sessionHours);

        if ($cap === null) {
            return null;
        }

        $used = (float) $workspace->getUsageSessionCredits()->value;

        return max(0.0, $cap - $used);
    }

    /**
     * Starts a session when billable usage is recorded.
     */
    public function ensureSessionForConsumption(WorkspaceEntity $workspace): void
    {
        if ($workspace->getUsageSessionResetsAt() !== null) {
            return;
        }

        $this->startSession($workspace);
    }

    private function startSession(WorkspaceEntity $workspace): void
    {
        $resetsAt = $this->now()->modify('+' . $this->sessionHours . ' hours');
        $workspace->startUsageSession($resetsAt);
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now');
    }

    private function assertValidSessionHours(int $sessionHours): void
    {
        if ($sessionHours < 1 || $sessionHours > 24) {
            throw new DomainException('Session hours must be between 1 and 24.');
        }
    }
}
