<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Conversation\Application\ConversationTool;
use Conversation\Domain\Entities\ConversationEntity;
use User\Domain\Entities\UserEntity;

/**
 * Interactive Claude-style elicitation cards for clarifying open briefs or proposing
 * creative/editorial directions before producing a video, course, or document.
 *
 * Strictly non-deterministic: the agent decides freely whether and when to call it.
 * Pause/resume is handled natively via ConversationToolbox::CONFIRMED.
 */
final class AskQuestionsTool implements ConversationTool
{
    public const MAX_QUESTIONS = 4;
    public const MAX_OPTIONS = 5;

    public function name(): string
    {
        return 'ask_questions';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Affiche une carte interactive moderne avec 1 à 4 questions courtes à choix cliquables (et option libre « Autre… ») pour clarifier rapidement une demande ouverte ou proposer 2–3 directions créatives/éditoriales avant de produire. '
                . 'Outil 100 % libre et non systématique : utilise-le UNIQUEMENT quand une précision débloque vraiment la qualité (brief très vague, public/format/ton indéterminé, hésitation entre plusieurs directions artistiques fortes). '
                . 'Ne l\'appelle JAMAIS si le créateur a déjà donné un brief précis, s\'il répond déjà à tes questions, ou s\'il te demande de lancer directement. '
                . 'Rédige des libellés courts (2 à 6 mots), une description d\'une ligne max par option, marque au plus une option `recommended: true` par question, et ne fournis `swatch` (ex. "#F6F3EC,#18181B,#5C7C67") QUE pour des questions qui comparent des ambiances visuelles / palettes réellement distinctes (jamais sur le public, la durée, le format, le ton ou l\'angle).',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'title' => [
                        'type' => 'string',
                        'description' => 'Titre court de la carte (ex. "Affinons la direction créative"). Optionnel.',
                    ],
                    'questions' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'maxItems' => self::MAX_QUESTIONS,
                        'description' => '1 à 4 questions courtes et à forte valeur ajoutée.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'id' => [
                                    'type' => 'string',
                                    'description' => 'Identifiant court unique (ex. "format", "ambiance", "voix").',
                                ],
                                'question' => [
                                    'type' => 'string',
                                    'description' => 'Question claire et directe en français.',
                                ],
                                'multi_select' => [
                                    'type' => 'boolean',
                                    'description' => 'True si plusieurs options peuvent être cochées en même temps. Défaut : false.',
                                ],
                                'allow_custom' => [
                                    'type' => 'boolean',
                                    'description' => 'True (défaut) pour afficher un champ libre « Autre… ».',
                                ],
                                'options' => [
                                    'type' => 'array',
                                    'minItems' => 2,
                                    'maxItems' => self::MAX_OPTIONS,
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'label' => [
                                                'type' => 'string',
                                                'description' => 'Libellé court de l\'option (2 à 6 mots).',
                                            ],
                                            'description' => [
                                                'type' => 'string',
                                                'description' => 'Courte précision en une ligne (rendu, émotion ou usage). Optionnel.',
                                            ],
                                            'recommended' => [
                                                'type' => 'boolean',
                                                'description' => 'True sur l\'option que tu recommandes le plus (au plus 1 par question).',
                                            ],
                                            'swatch' => [
                                                'type' => 'string',
                                                'description' => 'UNIQUEMENT pour des choix visuels/couleurs aux palettes distinctes : 2 à 4 couleurs hex séparées par des virgules (ex. "#F6F3EC,#18181B,#5C7C67"). OMETS ce champ pour toute question non visuelle (public, niveau, durée, format, ton, angle).',
                                            ],
                                            'style_id' => [
                                                'type' => 'string',
                                                'description' => 'Identifiant éventuel d\'une direction Style DNA proposée. Optionnel.',
                                            ],
                                        ],
                                        'required' => ['label'],
                                    ],
                                ],
                            ],
                            'required' => ['id', 'question', 'options'],
                        ],
                    ],
                ],
                'required' => ['questions'],
            ],
        ];
    }

    /**
     * Normalizes the structured user response submitted from the interactive card
     * so Claude receives clean, unambiguous selections.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $response = is_array($input['_response'] ?? null) ? $input['_response'] : [];
        $skipped = ($response['skipped'] ?? false) === true;

        if ($skipped) {
            return [
                'status' => 'skipped',
                'answers' => [],
                'note' => 'Le créateur te donne carte blanche sur ces choix. Prends tes meilleures décisions créatives et avance directement sans reposer ces questions.',
            ];
        }

        $rawAnswers = is_array($response['answers'] ?? null) ? $response['answers'] : [];
        $questions = self::sanitizeQuestions($input['questions'] ?? []);
        $formatted = [];

        foreach ($questions as $q) {
            $qid = $q['id'];
            $entry = $rawAnswers[$qid] ?? null;
            $selected = [];
            $custom = null;
            $styleIds = [];

            if (is_array($entry)) {
                $rawSelected = $entry['selected'] ?? [];
                if (is_string($rawSelected)) {
                    $rawSelected = [$rawSelected];
                }
                if (is_array($rawSelected)) {
                    $allowedLabels = [];
                    $styleByLabel = [];
                    foreach ($q['options'] as $opt) {
                        $allowedLabels[$opt['label']] = true;
                        if (isset($opt['style_id'])) {
                            $styleByLabel[$opt['label']] = $opt['style_id'];
                        }
                    }
                    foreach ($rawSelected as $choice) {
                        if (!is_string($choice)) {
                            continue;
                        }
                        $trimmed = trim($choice);
                        if ($trimmed !== '' && isset($allowedLabels[$trimmed])) {
                            $selected[] = $trimmed;
                        }
                    }
                    $selected = array_values(array_unique($selected));
                    if (!$q['multi_select'] && count($selected) > 1) {
                        $selected = [$selected[0]];
                    }
                    foreach ($selected as $chosenLabel) {
                        if (isset($styleByLabel[$chosenLabel])) {
                            $styleIds[] = $styleByLabel[$chosenLabel];
                        }
                    }
                }
                if (is_string($entry['custom'] ?? null)) {
                    $trimmedCustom = trim($entry['custom']);
                    if ($trimmedCustom !== '') {
                        $custom = mb_substr($trimmedCustom, 0, 500);
                    }
                }
            } elseif (is_string($entry) && trim($entry) !== '') {
                $selected = [mb_substr(trim($entry), 0, 200)];
            }

            if ($selected === [] && $custom === null) {
                continue;
            }

            $item = [
                'id' => $qid,
                'question' => $q['question'],
                'selected' => $selected,
            ];
            if ($custom !== null) {
                $item['custom'] = $custom;
            }
            if ($styleIds !== []) {
                $item['style_ids'] = array_values(array_unique($styleIds));
            }
            $formatted[] = $item;
        }

        if ($formatted === []) {
            return [
                'status' => 'skipped',
                'answers' => [],
                'note' => 'Aucune option spécifique sélectionnée : le créateur te laisse choisir la meilleure direction et avancer directement.',
            ];
        }

        return [
            'status' => 'answered',
            'answers' => $formatted,
            'note' => 'Le créateur a répondu via les cartes interactives. Enchaîne directement en appliquant exactement ses choix sans reposer de questions inutiles.',
        ];
    }

    /**
     * Sanitizes raw LLM question definitions for safe storage/rendering.
     *
     * @return list<array{id:string,question:string,multi_select:bool,allow_custom:bool,options:list<array<string,mixed>>}>
     */
    public static function sanitizeQuestions(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (array_slice(array_values($raw), 0, self::MAX_QUESTIONS) as $idx => $item) {
            if (!is_array($item)) {
                continue;
            }
            $question = is_string($item['question'] ?? null) ? trim($item['question']) : '';
            if ($question === '') {
                continue;
            }
            $id = is_string($item['id'] ?? null) && trim($item['id']) !== ''
                ? preg_replace('/[^a-zA-Z0-9_-]/', '_', trim($item['id']))
                : 'q' . ($idx + 1);
            $options = [];
            $rawOptions = is_array($item['options'] ?? null) ? $item['options'] : [];
            foreach (array_slice(array_values($rawOptions), 0, self::MAX_OPTIONS) as $opt) {
                if (is_string($opt) && trim($opt) !== '') {
                    $options[] = ['label' => mb_substr(trim($opt), 0, 120)];
                    continue;
                }
                if (!is_array($opt)) {
                    continue;
                }
                $label = is_string($opt['label'] ?? null) ? trim($opt['label']) : '';
                if ($label === '') {
                    continue;
                }
                $cleanOpt = ['label' => mb_substr($label, 0, 120)];
                if (is_string($opt['description'] ?? null) && trim($opt['description']) !== '') {
                    $cleanOpt['description'] = mb_substr(trim($opt['description']), 0, 220);
                }
                if (($opt['recommended'] ?? false) === true) {
                    $cleanOpt['recommended'] = true;
                }
                if (is_string($opt['swatch'] ?? null) && trim($opt['swatch']) !== '') {
                    $colors = array_values(array_filter(
                        array_map('trim', explode(',', $opt['swatch'])),
                        static fn(string $c): bool => preg_match('/\A#[0-9a-fA-F]{3,8}\z/', $c) === 1,
                    ));
                    if ($colors !== []) {
                        $cleanOpt['swatch'] = implode(',', array_slice($colors, 0, 4));
                    }
                }
                if (is_string($opt['style_id'] ?? null) && trim($opt['style_id']) !== '') {
                    $cleanOpt['style_id'] = mb_substr(trim($opt['style_id']), 0, 64);
                }
                $options[] = $cleanOpt;
            }
            if ($options === []) {
                continue;
            }
            // Strip identical decorative swatches repeated across non-visual options (e.g. audience/duration questions).
            $normalizedSwatches = [];
            foreach ($options as $opt) {
                if (isset($opt['swatch']) && is_string($opt['swatch']) && $opt['swatch'] !== '') {
                    $normalizedSwatches[strtolower($opt['swatch'])] = true;
                }
            }
            if (count($normalizedSwatches) === 1 && count($options) > 1) {
                $hasStyleRef = false;
                foreach ($options as $opt) {
                    if (isset($opt['style_id']) && $opt['style_id'] !== '') {
                        $hasStyleRef = true;
                        break;
                    }
                }
                if (!$hasStyleRef) {
                    foreach ($options as &$opt) {
                        unset($opt['swatch']);
                    }
                    unset($opt);
                }
            }
            $out[] = [
                'id' => (string) $id,
                'question' => mb_substr($question, 0, 240),
                'multi_select' => ($item['multi_select'] ?? false) === true,
                'allow_custom' => ($item['allow_custom'] ?? true) !== false,
                'options' => $options,
            ];
        }

        return $out;
    }
}
