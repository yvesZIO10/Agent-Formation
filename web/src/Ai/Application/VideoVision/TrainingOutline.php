<?php

declare(strict_types=1);

namespace Ai\Application\VideoVision;

/**
 * Condense a short reminder once, before creating the text cache, media asset and PDF pages.
 * Never trim the movie or its original captions. A longer recording keeps its natural structure.
 */
final class TrainingOutline
{
    /** @return array{steps:?int,quiz:?int} */
    private static function limits(?int $durationMs, ?string $instructions): array
    {
        $default = match (true) {
            $durationMs === null, $durationMs <= 0, $durationMs > 30000 => null,
            $durationMs <= 15000 => 1,
            default => 2,
        };
        $input = mb_strtolower($instructions ?? '');
        $count = '(?:[2-9]|[1-9]\d+|deux|trois|quatre|cinq|six|sept|huit|neuf|dix|plusieurs|toutes les|two|three|four|five|six|all)';
        $manySteps = preg_match('/\b' . $count . '\s+(?:étapes?|etapes?|chapitres?|steps?|chapters?)\b/u', $input);
        $manyQuestions = preg_match('/\b' . $count . '\s+(?:questions?|qcm)\b/u', $input);
        $noQuiz = preg_match('/\b(?:sans|aucun|pas de|no)\s+(?:quiz|qcm|questions?)\b/u', $input);

        return [
            'steps' => $manySteps ? null : $default,
            'quiz' => $noQuiz ? 0 : ($manyQuestions ? null : $default),
        ];
    }

    public static function guidance(?int $durationMs, ?string $instructions): string
    {
        $limits = self::limits($durationMs, $instructions);
        $steps = match ($limits['steps']) {
            1 => 'Capsule courte. Une seule étape pour toute la durée, du début à la fin. Regroupe les gestes en une consigne complète. Choisis l’image où le résultat et les repères sont lisibles ensemble. Laisse introduction_script et conclusion_script vides.',
            2 => 'Rappel court. Une ou deux étapes selon le nombre de décisions, en couvrant tout le film. Pas d’introduction ni de conclusion répétitive.',
            default => 'Une étape par action utile, dans l’ordre. Respecte le découpage demandé par le créateur.',
        };
        $quiz = match ($limits['quiz']) {
            0 => 'Laisse le tableau quiz vide.',
            1 => 'Pose une seule question de mise en situation, de type single. Propose trois actions plausibles, une seule juste. Teste la décision plutôt que le souvenir de la mise en scène.',
            2 => 'Propose une ou deux questions de mise en situation. Deux seulement si elles vérifient deux décisions distinctes.',
            default => 'Adapte le nombre de questions aux décisions distinctes et au format demandé par le créateur.',
        };

        return $steps . ' ' . $quiz;
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function prepare(array $data, ?int $durationMs, ?string $instructions): array
    {
        $limits = self::limits($durationMs, $instructions);
        $quiz = TrainingQuiz::valid((array) ($data['quiz'] ?? []));
        if ($limits['quiz'] !== null && count($quiz) > $limits['quiz']) {
            // Prefer an applicable scenario to a true/false variant of the same fact.
            usort($quiz, static fn(array $a, array $b): int => self::score($b) <=> self::score($a));
            $quiz = array_slice($quiz, 0, $limits['quiz']);
            usort($quiz, static fn(array $a, array $b): int => $a['grounded_at_ms'] <=> $b['grounded_at_ms']);
        }
        $data['quiz'] = $quiz;
        $limit = $limits['steps'];
        if (!$limit || !$durationMs || empty($data['steps']) || !is_array($data['steps'])) {
            return $data;
        }
        $steps = array_values(array_filter($data['steps'], 'is_array'));
        if (!$steps) {
            return $data;
        }
        usort($steps, static fn(array $a, array $b): int => (int) ($a['start_ms'] ?? 0) <=> (int) ($b['start_ms'] ?? 0));
        $groups = [$steps];
        if ($limit === 2 && count($steps) >= 2) {
            $index = intdiv(count($steps), 2);
            $groups = [array_slice($steps, 0, $index), array_slice($steps, $index)];
        }
        $breakpoint = max(100, min($durationMs - 100, (int) ($groups[1][0]['start_ms'] ?? $durationMs / 2)));
        $summary = is_array($data['summary'] ?? null) ? $data['summary'] : [];
        $data['steps'] = [];
        foreach ($groups as $i => $group) {
            $data['steps'][] = self::merge(
                $group,
                $i + 1,
                $i === 0 ? 0 : $breakpoint,
                $i === count($groups) - 1 ? $durationMs : $breakpoint,
                count($groups) === 1 ? trim((string) ($summary['title'] ?? '')) : '',
            );
        }
        $summary['introduction_script'] = '';
        $summary['conclusion_script'] = '';
        $data['summary'] = $summary;

        return $data;
    }

    /** @param array<string,mixed> $q */
    private static function score(array $q): int
    {
        return ($q['type'] === 'single' ? 2 : 0)
            + (count($q['choices']) >= 3 ? 1 : 0)
            + ($q['explanation'] !== '' ? 1 : 0)
            + (preg_match('/\b(vous|tu|usager|voyageur|visiteur|collègue|faire|agir|réagir)\b/ui', $q['prompt']) ? 2 : 0);
    }

    /**
     * @param list<array<string,mixed>> $group
     * @return array<string,mixed>
     */
    private static function merge(array $group, int $number, int $start, int $end, string $title): array
    {
        $result = $group[0];
        $result['step_no'] = $number;
        $result['start_ms'] = $start;
        $result['end_ms'] = $end;
        if (count($group) > 1 && $title !== '') {
            $result['title'] = $title;
        }

        // Prefer the final demonstration to an opening frame. Timed annotations retain their own offsets.
        $last = $group[array_key_last($group)];
        $key = (int) ($last['key_moment_ms'] ?? round($start + ($end - $start) * 0.7));
        $result['key_moment_ms'] = max($start, min($end - 100, $key));
        $result['keep_original_audio'] = in_array(true, array_column($group, 'keep_original_audio'), true);
        foreach (['gesture_detail', 'visual_check', 'narration_script'] as $field) {
            $texts = [];
            foreach ($group as $part) {
                $text = is_string($part[$field] ?? null) ? trim($part[$field]) : '';
                $key = mb_strtolower(rtrim($text, ".!? \t\n\r"));
                if ($key !== '') {
                    $texts[$key] ??= $text;
                }
            }
            $result[$field] = implode(' ', $texts);
        }
        foreach (['audio_cues', 'warnings', 'annotation_targets'] as $field) {
            $items = [];
            foreach ($group as $part) {
                foreach ((array) ($part[$field] ?? []) as $value) {
                    if (!in_array($value, $items, true)) {
                        $items[] = $value;
                    }
                }
            }
            $result[$field] = $items;
        }

        return $result;
    }
}
