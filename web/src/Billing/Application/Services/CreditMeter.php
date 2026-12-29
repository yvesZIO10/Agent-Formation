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

    /** A request that reads more tokens than this is paid, all of it, at the `:long:` lines of its model. */
    public const LONG_PROMPT = ['claude-haiku-5-5' => 100_000];

    /** The workspace already let through in this process: the steps of one answer are not refused half-way. */
    private ?string $checked = null;

    /** Credits taken by this process since it started. */
    private float $spent = 0.0;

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
        $this->spent += $price;

        return $price;
    }

    /** What this process has taken so far: read before and after an answer or a tool, the difference is its cost. */
    public function spent(): float
    {
        return $this->spent;
    }

    /**
     * The tokens of one answer of Claude or of a model of OpenRouter, as their `usage` gives them. OpenRouter's
     * lines have no cache: its tokens read or written count as input there.
     *
     * An answer can take several passes (the summary of a long thread, an adviser, another model after a refusal):
     * `iterations` lists them all, each at the price of its model, where the counts above it leave some out. A search
     * on the web is paid on top of the tokens it brings.
     *
     * @param array<string,mixed> $usage
     */
    public function chargeTokens(string $provider, string $model, array $usage, ?WorkspaceEntity $payer = null, ?UserEntity $by = null): float
    {
        $passes = is_array($usage['iterations'] ?? null) ? array_values(array_filter($usage['iterations'], is_array(...))) : [];
        $quantities = [];
        foreach ($passes === [] ? [$usage] : $passes as $i => $pass) {
            // Refused before a word, then answered by another model: Anthropic bills it for some reasons only, so we never do.
            if (($passes[$i + 1]['type'] ?? '') === 'fallback_message' && (float) ($pass['output_tokens'] ?? 0) === 0.0) {
                continue;
            }
            $prefix = $provider . '/';
            $answered = is_string($pass['model'] ?? null) ? $pass['model'] : $model;
            // A model the back office gives no price to is paid as the one that was asked for, never free.
            $prefix .= ($answered !== $model && $this->rates->creditsFor($prefix . $answered . ':output', 1.0) === null ? $model : $answered) . ':';
            $read = array_sum(array_map(static fn(string $f): float => (float) ($pass[$f] ?? 0), ['input_tokens', 'cache_read_input_tokens', 'cache_creation_input_tokens']));
            $prefix .= $provider === 'anthropic' && $read > (self::LONG_PROMPT[$answered] ?? INF) ? 'long:' : '';
            foreach (self::TOKENS as $field => $part) {
                $count = is_numeric($pass[$field] ?? null) ? (float) $pass[$field] : 0.0;
                // What is kept an hour costs twice the input, against 1.25 for five minutes, the price of the line.
                $count += $part === 'cache_write' && $provider === 'anthropic' ? 0.6 * (float) ($pass['cache_creation']['ephemeral_1h_input_tokens'] ?? 0) : 0.0;
                $quantities[$prefix . $part] = ($quantities[$prefix . $part] ?? 0.0) + $count;
            }
        }

        $quantities['anthropic/web_search:search'] = (float) ($usage['server_tool_use']['web_search_requests'] ?? 0);

        return $this->charge('text', $quantities, $model, $payer, $by);
    }

    private function workspace(): ?WorkspaceEntity
    {
        $id = $this->scope->workspaceId();

        return $id === null ? null : $this->em->find(WorkspaceEntity::class, $id);
    }
}
