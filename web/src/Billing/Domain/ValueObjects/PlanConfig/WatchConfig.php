<?php

declare(strict_types=1);

namespace Billing\Domain\ValueObjects\PlanConfig;

use JsonSerializable;
use Override;

final readonly class WatchConfig implements JsonSerializable
{
    public bool $isEnabled;
    public int $activeWatchCap;
    public ?int $monthlyCreditCap;
    public int $maxSourcesPerRun;

    /**
     * @param array{
     *     is_enabled?:bool,
     *     active_watch_cap?:int,
     *     monthly_provider_credit_cap?:null|int,
     *     max_sources_per_run?:int
     * } $config
     */
    public function __construct(array $config = [])
    {
        $this->isEnabled = $config['is_enabled'] ?? false;
        $this->activeWatchCap = $config['active_watch_cap'] ?? 10000;
        $this->monthlyCreditCap = $config[
            'monthly_provider_credit_cap'
        ] ?? null;
        $this->maxSourcesPerRun = $config['max_sources_per_run'] ?? 100;
    }

    /**
     * @return array{
     *     is_enabled:bool,
     *     active_watch_cap:int,
     *     monthly_provider_credit_cap:?int,
     *     max_sources_per_run:int
     * }
     */
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'is_enabled' => $this->isEnabled,
            'active_watch_cap' => max(0, $this->activeWatchCap),
            'monthly_provider_credit_cap' => $this->monthlyCreditCap === null
                ? null
                : max(0, $this->monthlyCreditCap),
            'max_sources_per_run' => max(1, min(1000, $this->maxSourcesPerRun)),
        ];
    }
}
