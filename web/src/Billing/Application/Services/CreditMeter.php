<?php

declare(strict_types=1);

namespace Billing\Application\Services;

use Billing\Domain\Exceptions\InsufficientCreditsException;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The one door of every cost center to the credits (crédit unifié, PR 3): the workspace of the request pays, the
 * person of the request is named in the journal. Outside a workspace (the super-admin, the platform's own work),
 * nobody pays. A line with no price yet (« À renseigner ») takes nothing.
 */
class CreditMeter
{
    /** Anthropic's names of the four kinds of tokens, and the line of each. */
    private const TOKENS = [
        'input_tokens' => 'input',
        'output_tokens' => 'output',
        'cache_read_input_tokens' => 'cache_read',
        'cache_creation_input_tokens' => 'cache_write',
    ];

    /** The workspace already let through in this process: the steps of one answer are not refused half-way. */
    private ?string $checked = null;

    public function __construct(
        private Credits $credits,
        private CreditRates $rates,
        private WorkspaceScope $scope,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * Refuses an action before it starts when the workspace has nothing left: once, for the first call of a
     * request, so an answer that calls Claude several times is never cut in two.
     *
     * ponytail: one check per process; a long-lived worker re-checks only when it changes workspace.
     *
     * @throws InsufficientCreditsException
     */
    public function assertCanSpend(): void
    {
        $workspace = $this->workspace();
        if ($workspace === null) {
            return;
        }
        $id = (string) $workspace->getId()->getValue();
        if ($this->checked === $id) {
            return;
        }
        $this->credits->assertCanConsume($workspace, null, $this->scope->userId());
        $this->checked = $id;
    }

    /**
     * The same refusal for a payer a worker names (a drawing of a film, asked by the studio): checked each time, the
     * studio serves every company, and against the cap of who asked for the film.
     *
     * @throws InsufficientCreditsException
     */
    public function assertCanPay(WorkspaceEntity $payer, ?UserEntity $by = null): void
    {
        $this->credits->assertCanConsume($payer, null, $by?->getId());
    }

    /**
     * Takes the credits of these quantities, each on its line of « Coûts et crédits ». The payer is the workspace of
     * the request, unless a worker or the cron names it (and who is named in the journal).
     *
     * @param array<string,float|int|null> $quantities line key => quantity in the line's unit
     */
    public function charge(string $kind, array $quantities, ?string $reference = null, ?WorkspaceEntity $payer = null, ?UserEntity $by = null): float
    {
        $workspace = $payer ?? $this->workspace();
        if ($workspace === null) {
            return 0.0;
        }
        $price = 0.0;
        foreach ($quantities as $key => $quantity) {
            if ($quantity !== null && $quantity > 0) {
                $price += $this->rates->creditsFor($key, (float) $quantity) ?? 0.0;
            }
        }
        if ($price <= 0) {
            return 0.0;
        }
        $userId = $payer === null ? $this->scope->userId() : null;
        $user = $by ?? ($userId === null ? null : $this->em->find(UserEntity::class, $userId));
        $this->credits->consume($workspace, $user, $kind, $price, $reference);

        return $price;
    }

    /**
     * The tokens of one answer of Claude or of a model of OpenRouter, as their `usage` gives them. OpenRouter's
     * lines have no cache: its tokens read or written count as input there.
     *
     * @param array<string,mixed> $usage
     */
    public function chargeTokens(bool $openRouter, string $model, array $usage): float
    {
        $prefix = ($openRouter ? 'openrouter/' : 'anthropic/') . $model . ':';
        $quantities = [];
        foreach (self::TOKENS as $field => $part) {
            $count = is_numeric($usage[$field] ?? null) ? (float) $usage[$field] : 0.0;
            $line = $openRouter && str_starts_with($part, 'cache') ? 'input' : $part;
            $quantities[$prefix . $line] = ($quantities[$prefix . $line] ?? 0.0) + $count;
        }

        return $this->charge('text', $quantities, $model);
    }

    private function workspace(): ?WorkspaceEntity
    {
        $id = $this->scope->workspaceId();

        return $id === null ? null : $this->em->find(WorkspaceEntity::class, $id);
    }
}
