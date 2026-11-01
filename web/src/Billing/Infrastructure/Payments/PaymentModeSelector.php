<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments;

final class PaymentModeSelector
{
    /**
     * @param non-empty-list<string> $allowedModes
     */
    public function normalize(
        ?string $mode,
        array $allowedModes,
        string $fallback
    ): string {
        $normalized = strtolower(trim((string) $mode));

        return in_array($normalized, $allowedModes, true)
            ? $normalized
            : $fallback;
    }

    /**
     * @template T
     * @param array<string,T> $valuesByMode
     * @return T|null
     */
    public function select(
        ?string $mode,
        array $valuesByMode,
        string $fallback
    ): mixed {
        if ($valuesByMode === []) {
            return null;
        }

        if (!array_key_exists($fallback, $valuesByMode)) {
            $fallback = (string) array_key_first($valuesByMode);
        }

        $selectedMode = $this->normalize(
            $mode,
            array_keys($valuesByMode),
            $fallback
        );

        return $valuesByMode[$selectedMode] ?? null;
    }
}
