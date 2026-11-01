<?php

declare(strict_types=1);

namespace Billing\Domain\ValueObjects\PlanConfig;

use JsonSerializable;
use Override;

/**
 * Ce qu'un forfait permet en routines d'Agent : combien peuvent être actives
 * dans un espace, et combien d'exécutions elles lancent par jour. C'est le
 * garde-fou de coût le plus simple, comme le plafond quotidien des Routines
 * de Claude, et il complète le budget par exécution.
 */
final readonly class RoutineConfig implements JsonSerializable
{
    public int $maxActive;
    public int $maxRunsPerDay;

    public function __construct(array $config = [])
    {
        $this->maxActive = max(0, (int) ($config['max_active'] ?? 10));
        $this->maxRunsPerDay = max(0, (int) ($config['max_runs_per_day'] ?? 50));
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return ['max_active' => $this->maxActive, 'max_runs_per_day' => $this->maxRunsPerDay];
    }
}
