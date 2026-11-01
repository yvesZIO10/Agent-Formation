<?php

declare(strict_types=1);

namespace Billing\Domain\ValueObjects\PlanConfig;

use JsonSerializable;
use Override;

final readonly class MemoryConfig implements JsonSerializable
{
    /**
     * Plafond dur du nombre de souvenirs par utilisateur.
     *
     * Ce n'est pas un chiffre arbitraire : le rappel charge les souvenirs par
     * une requete bornee a MaxResults::MAX, et la recherche vectorielle lit un
     * fichier JSON par souvenir avant un cosinus force brute en PHP. Au-dela,
     * un souvenir ancien deviendrait tout simplement invisible.
     */
    public const HARD_CAP = 250;

    public bool $isEnabled;
    public int $maxMemoriesPerUser;
    public bool $autoSaveEnabled;

    /**
     * @param array{
     *   is_enabled?:bool,
     *   max_memories_per_user?:int,
     *   auto_save_enabled?:bool
     * } $config
     */
    public function __construct(array $config = [])
    {
        $this->isEnabled = $config['is_enabled'] ?? false;
        $this->maxMemoriesPerUser = $config[
            'max_memories_per_user'
        ] ?? 200;
        $this->autoSaveEnabled = $config[
            'auto_save_enabled'
        ] ?? false;
    }

    public function cap(): int
    {
        return max(1, min(self::HARD_CAP, $this->maxMemoriesPerUser));
    }

    /**
     * @return array{
     *     is_enabled:bool,
     *     max_memories_per_user:int,
     *     auto_save_enabled:bool
     * }
     */
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'is_enabled' => $this->isEnabled,
            'max_memories_per_user' => $this->cap(),
            'auto_save_enabled' => $this->autoSaveEnabled,
        ];
    }
}
