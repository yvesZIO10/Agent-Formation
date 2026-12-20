<?php

declare(strict_types=1);

namespace Ai\Application\VideoVision;

use Learning\Domain\Entities\QuizQuestionEntity;

/** Validate once before the same quiz is used by the dossier, chat and course. */
final class TrainingQuiz
{
    /**
     * @param array<mixed> $raw
     * @return list<array<string,mixed>>
     */
    public static function valid(array $raw): array
    {
        /** @var array<array-key, array<string,mixed>> $kept */
        $kept = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $prompt = self::text($item['prompt'] ?? null);
            $type = self::text($item['type'] ?? 'single');
            $key = self::key($prompt);
            if (
                $key === '' || isset($kept[$key]) || mb_strlen($prompt) > QuizQuestionEntity::PROMPT_MAX
                || !in_array($type, ['single', 'multiple', 'true_false'], true)
            ) {
                continue;
            }
            $options = is_array($item['choices'] ?? null) ? array_values($item['choices']) : [];
            $answers = is_array($item['answers'] ?? null) ? array_values($item['answers']) : [];
            if ($type === 'true_false' && count($answers) === 1 && is_bool($answers[0])) {
                $options = ['Vrai', 'Faux'];
                $answers = [$answers[0] ? 0 : 1];
            }
            $map = $choices = $seen = [];
            foreach ($options as $idx => $option) {
                $label = self::text($option);
                if ($label === '') {
                    continue;
                }
                $choiceKey = mb_strtolower(preg_replace('/\s+/u', ' ', $label) ?? $label);
                if (isset($seen[$choiceKey]) || mb_strlen($label) > QuizQuestionEntity::CHOICE_MAX) {
                    continue 2;
                }
                $seen[$choiceKey] = true;
                $map[$idx] = count($choices);
                $choices[] = $label;
            }
            if (count($choices) < 2 || count($choices) > QuizQuestionEntity::CHOICES_MAX) {
                continue;
            }
            $right = [];
            foreach ($answers as $idx) {
                if ((!is_int($idx) && !(is_string($idx) && ctype_digit($idx))) || !isset($map[(int) $idx])) {
                    continue 2;
                }
                $right[$map[(int) $idx]] = true;
            }
            if ($right === [] || ($type !== 'multiple' && count($right) !== 1)) {
                continue;
            }
            if ($type === 'true_false') {
                $values = array_map(self::boolean(...), $choices);
                if (count($values) !== 2 || !in_array(true, $values, true) || !in_array(false, $values, true)) {
                    continue;
                }
            }
            ksort($right);
            $kept[$key] = [
                'type' => $type,
                'prompt' => $prompt,
                'choices' => $choices,
                'answers' => array_keys($right),
                'explanation' => mb_substr(self::text($item['explanation'] ?? ''), 0, QuizQuestionEntity::EXPLANATION_MAX),
                'grounded_at_ms' => max(0, (int) ($item['grounded_at_ms'] ?? 0)),
            ];
        }

        return array_values($kept);
    }

    /**
     * @param array<mixed> $raw
     * @return list<array<string,mixed>>
     */
    public static function forCourse(array $raw): array
    {
        $questions = array_slice(self::valid($raw), 0, 20);
        foreach ($questions as &$question) {
            unset($question['grounded_at_ms']);
            if ($question['type'] === 'true_false') {
                $question['answers'] = [self::boolean($question['choices'][$question['answers'][0]])];
                $question['choices'] = [];
            }
        }
        unset($question);

        return $questions;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '';
    }

    private static function key(string $value): string
    {
        return trim(preg_replace('/[\p{Z}\s\p{Pd},.?!’\x27]+/u', ' ', mb_strtolower($value)) ?? $value);
    }

    private static function boolean(string $value): ?bool
    {
        return match (self::key($value)) {
            'vrai', 'true', 'oui', 'yes' => true,
            'faux', 'false', 'non', 'no' => false,
            default => null,
        };
    }
}
