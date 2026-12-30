<?php

declare(strict_types=1);

namespace Billing\Application\Services;

use Ai\Application\ModuleModels;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 11, PR 11.3 (Brief C19) : Pre-execution credit estimator for long-running
 * confirmed actions (recording, chapter replay, video mount, film studio).
 * Never names AI/voice suppliers in any label or output.
 */
final class CreditEstimator
{
    /** Conservative average USD cost estimates used before execution (settled at real cost after). */
    private const BASE_USD_ESTIMATES = [
        'start_recording' => 0.35,
        'start_chapter_replay' => 0.18,
        'mount_video' => 0.08,
        'make_film' => 4.80,
    ];

    /**
     * The studio's price is its model's: 649 credits for 30 s and 1,383 for 158 s were measured on Sonnet (11/12/2026), and
     * Opus, its model since 26/12, costs twice as much by token.
     * ponytail: two films measured; measure again after a few made by Opus.
     */
    private const FILM_USD_BY_SECOND = 0.057;
    /** A whole film in « Standard » (scenario and making): 1.86 $ for 15 s and 3.45 $ for 155 s measured (27 to 30/12), with a margin. */
    private const STANDARD_USD = 1.80;
    private const STANDARD_USD_BY_SECOND = 0.012;
    /**
     * The making against its own scenario: 3.6 and 3.7 measured.
     * ponytail: 6.8 on 26/12, but the studio then paid its memory again seven times, corrected since; measure the next « Avancé » film.
     */
    private const MAKING_BY_SCENARIO = 3.7;
    /** The same in « Standard », where a scenario weighs more in a short film: 1.41 and 1.45 for 15 s, 1.9 for 155 s, with a margin. */
    private const STANDARD_MAKING_BY_SCENARIO = 1.55;
    private const STANDARD_MAKING_BY_SECOND = 0.0035;
    /** The length taken for a film that did not say its own. */
    private const USUAL_SECONDS = 60;
    /** A retouch against the film it corrects: from 1.35 to 2.1 measured. */
    private const RETOUCH_BY_MAKING = 1.7;

    /** Average cloud browser capture minutes billed per recording pass (settled at actual runtime). */
    private const CLOUD_CAPTURE_ESTIMATED_MINUTES = 3.0;

    public function __construct(
        private CreditRates $rates,
        private Credits $credits,
        private ?ModuleModels $modules = null,
    ) {
    }

    /**
     * Estimates credits and balance share for a Criterion 14 tool call before human confirmation.
     * Returns null for non-billable or zero-cost confirmations (e.g. `publish_course`, `assign_course`).
     *
     * @param array<string,mixed> $input
     * @return array{estimated_credits:float,available_credits:float,share_pct:?float,sufficient:bool}|null
     */
    public function forToolCall(WorkspaceEntity $workspace, string $toolName, array $input = []): ?array
    {
        $usd = $this->estimateUsd($toolName, $input);
        if ($usd === null) {
            return null;
        }

        $settings = $this->rates->settings();
        $perUsd = $settings['per_usd'];
        if ($perUsd === null || $perUsd <= 0.0) {
            return null;
        }

        $estimatedCredits = round(CreditRates::priced($usd, $settings['default_margin']) * $perUsd, 2);
        if ($toolName === 'make_film' && is_string($input['film'] ?? null)) {
            $debits = $this->credits->filmDebits($workspace, $input['film']);
            $estimatedCredits = $debits === [] ? $estimatedCredits : round(max($debits) * self::RETOUCH_BY_MAKING, 2);
        }
        if ($toolName === 'start_recording' && ($input['execution_target'] ?? null) === 'cloud') {
            $cloudCredits = $this->rates->creditsFor('browser:cloud_capture:minute', self::CLOUD_CAPTURE_ESTIMATED_MINUTES);
            if ($cloudCredits !== null && $cloudCredits > 0.0) {
                $estimatedCredits = round($estimatedCredits + $cloudCredits, 2);
            }
        }
        if ($estimatedCredits <= 0.0) {
            return null;
        }

        return $this->against($workspace, $estimatedCredits);
    }

    /**
     * What a film was debited so far, and what its making should cost, read from what its scenario did.
     *
     * @return array{debited:?float,making:array{estimated_credits:float,available_credits:float,share_pct:?float,sufficient:bool}|null}
     */
    public function ofFilm(WorkspaceEntity $workspace, string $film, ?string $quality = null, ?int $seconds = null): array
    {
        $debits = $this->credits->filmDebits($workspace, $film);
        $byScenario = $quality === 'standard'
            ? self::STANDARD_MAKING_BY_SCENARIO + self::STANDARD_MAKING_BY_SECOND * ($seconds ?? self::USUAL_SECONDS)
            : self::MAKING_BY_SCENARIO;

        return $debits === [] ? ['debited' => null, 'making' => null] : [
            'debited' => round(array_sum($debits), 6),
            // The dearest passage is the first writing: its corrections, cheaper, say nothing of the making.
            'making' => $this->against($workspace, round(max($debits) * $byScenario, 2)),
        ];
    }

    /** @return array{estimated_credits:float,available_credits:float,share_pct:?float,sufficient:bool} */
    private function against(WorkspaceEntity $workspace, float $estimatedCredits): array
    {
        $balance = $this->credits->balance($workspace);
        $available = round((float) $balance['available'], 2);
        $sharePct = $available > 0
            ? round(min(100.0, ($estimatedCredits / $available) * 100.0), 1)
            : 100.0;

        return [
            'estimated_credits' => $estimatedCredits,
            'available_credits' => $available,
            'share_pct' => $sharePct,
            'sufficient' => $available >= $estimatedCredits,
        ];
    }

    /**
     * Reserves estimated credits before executing a confirmed long-running action.
     * Returns the reserved amount (0.0 if the tool is non-billable or rates are not configured).
     *
     * @param array<string,mixed> $input
     * @throws \Billing\Domain\Exceptions\InsufficientCreditsException
     */
    public function reserveForToolCall(WorkspaceEntity $workspace, string $toolName, array $input = []): float
    {
        $estimate = $this->forToolCall($workspace, $toolName, $input);
        if ($estimate === null || $estimate['estimated_credits'] <= 0.0) {
            return 0.0;
        }

        $amount = $estimate['estimated_credits'];
        $this->credits->reserve($workspace, $amount);

        return $amount;
    }

    public function release(WorkspaceEntity $workspace, float $reserved): void
    {
        if ($reserved > 0.0) {
            $this->credits->release($workspace, $reserved);
        }
    }

    /** The price of the model set for this quality, against the one the films above were measured on (Sonnet 5.6, Opus 5.6). */
    private function againstMeasured(bool $standard): float
    {
        $model = $this->modules?->of($standard ? ModuleModels::FILM_STANDARD : ModuleModels::FILM_ADVANCED)['model'] ?? null;
        $prices = $model === null ? null : $this->modules->prices($model);

        return $prices === null || $prices['output'] <= 0 ? 1.0 : $prices['output'] / ($standard ? 10.0 : 20.0);
    }

    /** @param array<string,mixed> $input */
    private function estimateUsd(string $toolName, array $input): ?float
    {
        if (!isset(self::BASE_USD_ESTIMATES[$toolName])) {
            return null;
        }
        $base = self::BASE_USD_ESTIMATES[$toolName];

        if ($toolName === 'make_film') {
            $duration = isset($input['duration_sec']) && is_numeric($input['duration_sec'])
                ? max(10, min(300, (int) $input['duration_sec']))
                : 30;

            $standard = ($input['quality'] ?? null) === 'standard';

            $usd = $standard ? self::STANDARD_USD + $duration * self::STANDARD_USD_BY_SECOND : $base + $duration * self::FILM_USD_BY_SECOND;

            return round($usd * $this->againstMeasured($standard), 3);
        }

        if ($toolName === 'start_chapter_replay') {
            $chapters = is_array($input['chapters'] ?? null) ? max(1, count($input['chapters'])) : 1;

            return round($base * $chapters, 3);
        }

        return $base;
    }
}
