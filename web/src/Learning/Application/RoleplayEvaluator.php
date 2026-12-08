<?php

declare(strict_types=1);

namespace Learning\Application;

use Learning\Domain\Entities\RoleplayScenarioEntity;
use Shared\Domain\ProviderNames;

/**
 * Lot 17, PR 17.3: Deterministic AI Oral Roleplay rubric evaluator in strict JSON with timestamped citations.
 * - Evaluates every weighted criterion against real learner turns (`role === 'learner'`).
 * - Anchors every citation to an actual timestamped turn from the transcript (never fabricated).
 * - Enforces strict server-side pass rules: a missed mandatory criterion ALWAYS forces `passed = false`
 *   even when `score_percent >= pass_percent`.
 * - Flags `requires_trainer_signoff = true` for Enterprise certifying custom compliance scenarios.
 * - Applies `ProviderNames::hide()` across every generated string.
 */
final class RoleplayEvaluator
{
    /** Common French stop-words ignored when matching rubric criteria against learner turns. */
    private const STOP_WORDS = [
        'avec', 'avoir', 'cette', 'comme', 'dans', 'deja', 'depuis', 'dois', 'doit', 'donc',
        'elle', 'elles', 'entre', 'etait', 'etre', 'faire', 'fait', 'faut', 'il', 'ils',
        'leur', 'leurs', 'mais', 'meme', 'nous', 'parce', 'plus', 'pour', 'quand', 'quel',
        'quelle', 'quelles', 'quels', 'sans', 'sera', 'sont', 'sous', 'suis', 'sur', 'tous',
        'tout', 'toute', 'toutes', 'tres', 'vers', 'vous', 'votre', 'vos', 'une', 'des',
        'les', 'aux', 'par', 'pas', 'que', 'qui', 'quoi', 'est', 'son', 'ses', 'mes', 'nos',
        'apprenant', 'client', 'interlocuteur', 'utilisateur', 'critere', 'echange', 'oral',
    ];

    /**
     * Evaluates a learner's timestamped transcript against the scenario's weighted rubric.
     *
     * @param list<array{role:string,text:string,t_sec:int}> $transcript
     * @return array{
     *   version:int,
     *   score_percent:int,
     *   pass_percent:int,
     *   passed:bool,
     *   mandatory_failed:bool,
     *   requires_trainer_signoff:bool,
     *   earned_weight:int,
     *   total_weight:int,
     *   duration_seconds:int,
     *   summary:string,
     *   criteria:list<array{
     *     id:string,
     *     label:string,
     *     weight:int,
     *     earned_weight:int,
     *     mandatory:bool,
     *     status:string,
     *     citation:array{t_sec:int,quote:string}|null,
     *     feedback:string
     *   }>
     * }
     */
    public function evaluate(RoleplayScenarioEntity $scenario, array $transcript, int $durationSeconds): array
    {
        $learnerTurns = [];
        foreach ($transcript as $turn) {
            if ($turn['role'] !== 'learner') {
                continue;
            }
            $clean = ProviderNames::hide(trim($turn['text']));
            if ($clean === '') {
                continue;
            }
            $learnerTurns[] = [
                'text' => $clean,
                't_sec' => max(0, $turn['t_sec']),
                'tokens' => $this->tokenize($clean),
            ];
        }

        $evaluatedCriteria = [];
        $totalWeight = 0;
        $earnedWeight = 0;
        $mandatoryFailed = false;

        foreach ($scenario->getRubric() as $criterion) {
            $weight = max(1, (int) $criterion['weight']);
            $mandatory = (bool) $criterion['mandatory'];
            $label = ProviderNames::hide($criterion['label']);
            $description = ProviderNames::hide($criterion['description']);
            $totalWeight += $weight;

            $keywords = $this->tokenize($label . ' ' . $description);
            $bestTurn = null;
            $bestRatio = 0.0;
            $bestHits = 0;

            foreach ($learnerTurns as $turn) {
                $hits = $this->matchScore($keywords, $turn['tokens']);
                $ratio = $keywords === [] ? 0.0 : ($hits / count($keywords));
                if ($hits > $bestHits || ($hits === $bestHits && $ratio > $bestRatio)) {
                    $bestHits = $hits;
                    $bestRatio = $ratio;
                    $bestTurn = $turn;
                }
            }

            // Also evaluate cumulative coverage across all learner turns so multi-turn answers count fairly.
            $allLearnerTokens = [];
            foreach ($learnerTurns as $turn) {
                foreach ($turn['tokens'] as $tok) {
                    $allLearnerTokens[$tok] = $tok;
                }
            }
            $globalHits = $this->matchScore($keywords, array_values($allLearnerTokens));
            $globalRatio = $keywords === [] ? 0.0 : ($globalHits / count($keywords));

            if ($learnerTurns === []) {
                $status = 'missed';
                $earned = 0;
                $citation = null;
                $feedback = 'Aucune prise de parole enregistrée pour valider ce critère.';
            } elseif ($globalRatio >= 0.45 || $globalHits >= 3 || ($bestRatio >= 0.5 && $bestHits >= 2)) {
                $status = 'met';
                $earned = $weight;
                $citation = $bestTurn !== null
                    ? ['t_sec' => $bestTurn['t_sec'], 'quote' => mb_substr($bestTurn['text'], 0, 220)]
                    : null;
                $feedback = 'Critère atteint : les éléments attendus ont été formulés clairement pendant l’échange.';
            } elseif ($globalHits >= 1) {
                $status = 'partial';
                $earned = (int) round($weight * 0.5);
                $citation = $bestTurn !== null
                    ? ['t_sec' => $bestTurn['t_sec'], 'quote' => mb_substr($bestTurn['text'], 0, 220)]
                    : null;
                $feedback = 'Critère partiellement abordé : précisez davantage les points clés attendus lors du prochain essai.';
            } else {
                $status = 'missed';
                $earned = 0;
                $citation = null;
                $feedback = 'Critère non détecté dans la transcription : pensez à couvrir explicitement ce point à l’oral.';
            }

            if ($mandatory && $status !== 'met') {
                $mandatoryFailed = true;
            }
            $earnedWeight += $earned;

            $evaluatedCriteria[] = [
                'id' => $criterion['id'],
                'label' => $label,
                'weight' => $weight,
                'earned_weight' => $earned,
                'mandatory' => $mandatory,
                'status' => $status,
                'citation' => $citation,
                'feedback' => ProviderNames::hide($feedback),
            ];
        }

        return self::computeOutcome(
            $scenario,
            $evaluatedCriteria,
            $totalWeight,
            $earnedWeight,
            $mandatoryFailed,
            $durationSeconds,
        );
    }

    /**
     * Pure deterministic outcome computation from already-scored criteria (used by both evaluator and tests).
     *
     * @param list<array{
     *   id:string,
     *   label:string,
     *   weight:int,
     *   earned_weight:int,
     *   mandatory:bool,
     *   status:string,
     *   citation:array{t_sec:int,quote:string}|null,
     *   feedback:string
     * }> $criteria
     * @return array{
     *   version:int,
     *   score_percent:int,
     *   pass_percent:int,
     *   passed:bool,
     *   mandatory_failed:bool,
     *   requires_trainer_signoff:bool,
     *   earned_weight:int,
     *   total_weight:int,
     *   duration_seconds:int,
     *   summary:string,
     *   criteria:list<array{
     *     id:string,
     *     label:string,
     *     weight:int,
     *     earned_weight:int,
     *     mandatory:bool,
     *     status:string,
     *     citation:array{t_sec:int,quote:string}|null,
     *     feedback:string
     *   }>
     * }
     */
    public static function computeOutcome(
        RoleplayScenarioEntity $scenario,
        array $criteria,
        int $totalWeight,
        int $earnedWeight,
        bool $mandatoryFailed,
        int $durationSeconds,
    ): array {
        $scorePercent = $totalWeight > 0
            ? max(0, min(100, (int) round(($earnedWeight / $totalWeight) * 100)))
            : 0;
        $passPercent = $scenario->getPassPercent();
        $passed = ($scorePercent >= $passPercent) && !$mandatoryFailed;
        $requiresSignoff = $scenario->isCustomCompliance()
            && $scenario->getMode() === RoleplayScenarioEntity::MODE_CERTIFYING;

        if ($passed && $requiresSignoff) {
            $summary = sprintf(
                'Score obtenu : %d %% (seuil %d %%). Tous les critères obligatoires sont atteints ; validation finale du formateur requise pour la conformité.',
                $scorePercent,
                $passPercent,
            );
        } elseif ($passed) {
            $summary = sprintf(
                'Mise en situation réussie avec %d %% (seuil %d %%).',
                $scorePercent,
                $passPercent,
            );
        } elseif ($mandatoryFailed) {
            $summary = sprintf(
                'Score obtenu : %d %%, mais au moins un critère obligatoire n’est pas atteint.',
                $scorePercent,
            );
        } else {
            $summary = sprintf(
                'Score obtenu : %d %% (seuil attendu : %d %%). Consultez les critères ci-dessous pour progresser.',
                $scorePercent,
                $passPercent,
            );
        }

        return [
            'version' => 1,
            'score_percent' => $scorePercent,
            'pass_percent' => $passPercent,
            'passed' => $passed,
            'mandatory_failed' => $mandatoryFailed,
            'requires_trainer_signoff' => $requiresSignoff,
            'earned_weight' => $earnedWeight,
            'total_weight' => $totalWeight,
            'duration_seconds' => max(0, $durationSeconds),
            'summary' => ProviderNames::hide($summary),
            'criteria' => $criteria,
        ];
    }

    /**
     * Normalizes accents/case and returns unique meaningful tokens (>= 3 chars, excluding stop-words).
     *
     * @return list<string>
     */
    private function tokenize(string $text): array
    {
        $ascii = strtr(mb_strtolower($text), [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'í' => 'i',
            'ô' => 'o', 'ö' => 'o', 'ó' => 'o',
            'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u',
            'ç' => 'c', 'œ' => 'oe', 'æ' => 'ae',
        ]);
        $parts = preg_split('/[^a-z0-9]+/', $ascii) ?: [];
        $tokens = [];
        foreach ($parts as $p) {
            if (strlen($p) < 3 || in_array($p, self::STOP_WORDS, true)) {
                continue;
            }
            $tokens[$p] = $p;
        }

        return array_values($tokens);
    }

    /**
     * Counts keyword matches using exact equality or shared 5-character stem prefix (handles French verb/plural forms).
     *
     * @param list<string> $keywords
     * @param list<string> $turnTokens
     */
    private function matchScore(array $keywords, array $turnTokens): int
    {
        if ($keywords === [] || $turnTokens === []) {
            return 0;
        }
        $hits = 0;
        foreach ($keywords as $kw) {
            $kwPrefix = strlen($kw) >= 5 ? substr($kw, 0, 5) : $kw;
            foreach ($turnTokens as $tok) {
                if ($tok === $kw || (strlen($kw) >= 5 && strlen($tok) >= 5 && substr($tok, 0, 5) === $kwPrefix)) {
                    $hits++;
                    break;
                }
            }
        }

        return $hits;
    }
}
