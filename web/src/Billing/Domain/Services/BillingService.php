<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\ValueObjects\Model;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\Exceptions\UsageLimitException;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Psr\EventDispatcher\EventDispatcherInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

class BillingService
{
    private bool $allowNegative;

    /** Vrai le temps d'un appel dont un autre payeur règle la dépense. */
    private bool $paidElsewhere = false;

    public function __construct(
        private UsageWindowService $usageWindow,
        private ByokCreditEligibility $byok,
        private EventDispatcherInterface $dispatcher,
        #[Inject('option.billing.usage_mode')]
        private string $usageMode = 'unpaced',
        #[Inject('option.billing.negative_balance_enabled')]
        mixed $allowNegative = null,
        // Locks the workspace row around every change (C2-31). Absent only
        // in unit tests that work on entities never written to a database.
        private ?WorkspaceCreditLedger $ledger = null,
    ) {
        $this->allowNegative = (bool) $allowNegative;
    }

    /**
     * Exécute un appel dont la dépense est déjà réservée et sera réglée
     * ailleurs : ni contrôle, ni réservation, ni débit sur l'espace pendant
     * ce temps. Le travail d'un Agent paie ainsi ses générations une seule
     * fois, dans son propre plafond.
     *
     * @template T
     * @param callable(): T $call
     * @return T
     */
    public function paidElsewhere(callable $call): mixed
    {
        $previous = $this->paidElsewhere;
        $this->paidElsewhere = true;
        try {
            return $call();
        } finally {
            $this->paidElsewhere = $previous;
        }
    }

    private function deducts(WorkspaceEntity $workspace, ?Model $model): bool
    {
        return !$this->paidElsewhere && $this->byok->willDeductCredits($workspace, $model);
    }

    public function assertCanConsume(
        WorkspaceEntity $workspace,
        ?Model $model = null,
    ): void {
        if (!$this->deducts($workspace, $model)) {
            return;
        }

        if ($this->usageMode !== 'session') {
            $this->assertHasBillableCredits($workspace);
            return;
        }

        if ($this->usageWindow->isSessionCapReached($workspace)) {
            if ($this->hasAddonCredits($workspace)) {
                return;
            }

            throw new UsageLimitException();
        }

        $this->assertHasBillableCredits($workspace);
    }

    public function isBillable(
        WorkspaceEntity $workspace,
        ?Model $model = null,
    ): bool {
        return $this->deducts($workspace, $model);
    }

    public function reserve(
        WorkspaceEntity $workspace,
        CreditCount $estimate,
        ?Model $model = null,
    ): void {
        if (!$this->deducts($workspace, $model)) {
            return;
        }

        // The check and the allocation run on the same locked balance (C2-31).
        $this->guarded($workspace, function () use ($workspace, $estimate): void {
            if (
                !$workspace->hasSufficientCredit($estimate)
                || !$this->hasSufficientSessionCredit($workspace, $estimate)
            ) {
                $total = $workspace->getTotalCreditCount()->value;
                $available = $total === null
                    ? null
                    : (float) $total - (float) $workspace->getAllocatedCreditCount()->value;

                throw InsufficientCreditsException::forShortfall((float) $estimate->value, $available);
            }

            $workspace->allocate($estimate);
        });
    }

    /** The caller must atomically verify the original debit and journal the restitution. */
    public function restoreVerifiedCredits(WorkspaceEntity $workspace, CreditCount $amount): void
    {
        if ($amount->value === null || !is_finite((float) $amount->value) || $amount->value <= 0) {
            throw new \InvalidArgumentException('A credit restitution must be finite and positive.');
        }
        // Restitutions remain usable even when the original subscription has ended.
        $workspace->addCredits($amount);
    }

    public function release(
        WorkspaceEntity $workspace,
        CreditCount $estimate,
        ?Model $model = null,
    ): void {
        if (!$this->deducts($workspace, $model)) {
            return;
        }

        if ((float) $estimate->value <= 0) {
            return;
        }

        $this->guarded($workspace, static function () use ($workspace, $estimate): void {
            $workspace->unallocate($estimate);
        });
    }

    public function consume(
        WorkspaceEntity $workspace,
        CreditCount $cost,
        ?Model $model = null,
    ): void {
        if (!$this->deducts($workspace, $model)) {
            return;
        }

        if (is_null($cost->value) || (float) $cost->value <= 0) {
            return;
        }

        $this->guarded($workspace, function () use ($workspace, $cost): void {
            $this->deduct($workspace, $cost);
        });

        $this->dispatchUsage($workspace, $cost);
    }

    /** Runs a change of the balance under the row lock when a ledger is set. */
    private function guarded(WorkspaceEntity $workspace, callable $mutation): void
    {
        if ($this->ledger === null) {
            $mutation();

            return;
        }

        $this->ledger->apply($workspace, $mutation);
    }

    private function deduct(WorkspaceEntity $workspace, CreditCount $cost): void
    {
        if ($this->usageMode !== 'session') {
            $workspace->deductCredit($cost, $this->allowNegative);

            return;
        }

        $this->usageWindow->ensureSessionForConsumption($workspace);
        $includedValue = $this->includedCreditAvailable($workspace);
        $costValue = (float) $cost->value;
        $includedCost = $includedValue === null
            ? $costValue
            : min($costValue, $includedValue);
        if ($includedCost > 0) {
            $included = new CreditCount($includedCost);
            $workspace->deductCredit($included, $this->allowNegative);
            $workspace->addUsageSessionCredits($included);
        }

        $addonCost = $costValue - $includedCost;
        if ($addonCost > 0) {
            $workspace->deductAddonCredit(
                new CreditCount($addonCost),
                $this->allowNegative,
            );
        }
    }

    private function assertHasBillableCredits(WorkspaceEntity $workspace): void
    {
        $total = $workspace->getTotalCreditCount()->value;

        if ($total !== null && (float) $total <= 0) {
            throw new InsufficientCreditsException();
        }
    }

    private function hasAddonCredits(WorkspaceEntity $workspace): bool
    {
        $addon = $workspace->getCreditCount()->value;

        return $addon === null || (float) $addon > 0;
    }

    private function hasSufficientSessionCredit(
        WorkspaceEntity $workspace,
        CreditCount $estimate
    ): bool {
        if ($this->usageMode !== 'session' || $estimate->value === null) {
            return true;
        }

        $included = $this->includedCreditAvailable($workspace);
        $addon = $workspace->getCreditCount()->value;

        if ($included === null || $addon === null) {
            return true;
        }

        $available = $included
            + (float) $addon
            - (float) $workspace->getAllocatedCreditCount()->value;

        return $available >= (float) $estimate->value;
    }

    private function includedCreditAvailable(WorkspaceEntity $workspace): ?float
    {
        $remaining = $this->usageWindow->remainingCreditsForWorkspace($workspace);
        if ($remaining === null) {
            return null;
        }

        $subscriptionCredit = $workspace->getSubscription()?->getCredit()->value;
        if ($subscriptionCredit === null) {
            return $remaining;
        }

        return min($remaining, max(0.0, (float) $subscriptionCredit));
    }

    private function dispatchUsage(
        WorkspaceEntity $workspace,
        CreditCount $cost,
    ): void {
        $this->dispatcher->dispatch(
            new CreditUsageEvent($workspace, $cost),
        );
    }
}
