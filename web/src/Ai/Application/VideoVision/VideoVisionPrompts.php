<?php

declare(strict_types=1);

namespace Ai\Application\VideoVision;

use Conversation\Domain\Entities\VideoVisionJobEntity;

/**
 * Provider-agnostic prompts, strict JSON schemas, and Markdown renderer for the Video Vision Engine.
 * Produces structured training dossiers (steps, fine gestures, audio cues, warnings, annotation targets,
 * narration script, quiz) as well as analytical reports and film-studio style reference sheets.
 */
final class VideoVisionPrompts
{
    public static function time(float $seconds): string
    {
        $seconds = max(0.0, $seconds);

        return sprintf('%d:%04.1f', intdiv((int) $seconds, 60), fmod($seconds, 60.0));
    }

    public static function msToClock(int $ms): string
    {
        return self::time($ms / 1000.0);
    }

    /**
     * Builds the instruction prompt for the requested mode.
     */
    public static function buildPrompt(VideoVisionRequest $request, bool $nativeAudio): string
    {
        $facts = $request->facts;
        $cuts = $facts['cuts'] === []
            ? 'aucune coupe nette (plan continu ou fondus)'
            : implode(', ', array_map(self::time(...), $facts['cuts']));
        $measures = sprintf(
            'Durée : %s. Résolution : %s. Cadence : %s ips. Piste audio : %s. Coupes mesurées : %s.',
            $facts['duration'] === null ? 'inconnue' : self::time((float) $facts['duration']),
            $facts['size'] ?? 'inconnue',
            $facts['fps'] !== null ? number_format((float) $facts['fps'], 1) : 'inconnue',
            $facts['has_audio'] ? 'présente' : 'absente',
            $cuts,
        );
        $extra = $request->instructions !== null && $request->instructions !== ''
            ? "\nConsigne spécifique du créateur : " . $request->instructions . "\n"
            : '';

        if ($request->mode === VideoVisionJobEntity::MODE_REFERENCE) {
            return self::referencePrompt($measures, $request->transcript, $extra, $nativeAudio);
        }

        if ($request->mode === VideoVisionJobEntity::MODE_ANALYZE) {
            return self::analyzePrompt($measures, $request->transcript, $extra, $nativeAudio);
        }

        if ($request->mode === VideoVisionJobEntity::MODE_QA) {
            return self::qaPrompt($measures, $request->transcript, $extra, $nativeAudio);
        }

        $milliseconds = isset($facts['duration']) ? (int) round((float) $facts['duration'] * 1000) : null;

        return self::trainingPrompt(
            $measures,
            $request->transcript,
            $extra,
            $nativeAudio,
            TrainingOutline::guidance($milliseconds, $request->instructions)
        );
    }

    /**
     * Strict JSON Schema for `training`, `analyze`, and `qa` modes (compatible with OpenAI Responses `strict: true`).
     *
     * @return array<string,mixed>
     */
    public static function jsonSchema(string $mode): array
    {
        if ($mode === VideoVisionJobEntity::MODE_QA) {
            return [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => [
                    'title',
                    'overall_score',
                    'verdict',
                    'summary',
                    'sync_check',
                    'visual_check',
                    'audio_check',
                    'issues',
                    'strengths',
                ],
                'properties' => [
                    'title' => ['type' => 'string'],
                    'overall_score' => ['type' => 'integer'],
                    'verdict' => ['type' => 'string', 'enum' => ['ready', 'minor_fixes', 'needs_rework']],
                    'summary' => ['type' => 'string'],
                    'sync_check' => ['type' => 'string'],
                    'visual_check' => ['type' => 'string'],
                    'audio_check' => ['type' => 'string'],
                    'issues' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'required' => ['at_ms', 'end_ms', 'severity', 'category', 'description', 'fix_suggestion'],
                            'properties' => [
                                'at_ms' => ['type' => 'integer'],
                                'end_ms' => ['type' => 'integer'],
                                'severity' => ['type' => 'string', 'enum' => ['critical', 'major', 'minor']],
                                'category' => ['type' => 'string', 'enum' => ['sync', 'timing', 'visual', 'audio', 'subtitles', 'overlay', 'framing']],
                                'description' => ['type' => 'string'],
                                'fix_suggestion' => ['type' => 'string'],
                            ],
                        ],
                    ],
                    'strengths' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
            ];
        }

        if ($mode === VideoVisionJobEntity::MODE_ANALYZE) {
            return [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['summary', 'timeline', 'audio_highlights', 'findings', 'recommendations'],
                'properties' => [
                    'summary' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['title', 'overview', 'context', 'key_takeaways'],
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'overview' => ['type' => 'string'],
                            'context' => ['type' => 'string'],
                            'key_takeaways' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                    ],
                    'timeline' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'required' => ['start_ms', 'end_ms', 'key_moment_ms', 'title', 'visual_observation', 'audio_observation'],
                            'properties' => [
                                'start_ms' => ['type' => 'integer'],
                                'end_ms' => ['type' => 'integer'],
                                'key_moment_ms' => ['type' => 'integer'],
                                'title' => ['type' => 'string'],
                                'visual_observation' => ['type' => 'string'],
                                'audio_observation' => ['type' => 'string'],
                            ],
                        ],
                    ],
                    'audio_highlights' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'required' => ['at_ms', 'end_ms', 'kind', 'description', 'significance'],
                            'properties' => [
                                'at_ms' => ['type' => 'integer'],
                                'end_ms' => ['type' => 'integer'],
                                'kind' => ['type' => 'string', 'enum' => ['mechanical_sound', 'voice_tone', 'hesitation', 'alert_beep', 'background', 'other']],
                                'description' => ['type' => 'string'],
                                'significance' => ['type' => 'string'],
                            ],
                        ],
                    ],
                    'findings' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'required' => ['at_ms', 'severity', 'category', 'description', 'suggestion'],
                            'properties' => [
                                'at_ms' => ['type' => 'integer'],
                                'severity' => ['type' => 'string', 'enum' => ['critical', 'warning', 'info']],
                                'category' => ['type' => 'string'],
                                'description' => ['type' => 'string'],
                                'suggestion' => ['type' => 'string'],
                            ],
                        ],
                    ],
                    'recommendations' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
            ];
        }

        // Default: `training` — complete instructional dossier ready for MediaAsset, GuidePages, edit_video, build_course.
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['summary', 'steps', 'audio_highlights', 'errors_and_pitfalls', 'quiz', 'montage_notes'],
            'properties' => [
                'summary' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['title', 'subject', 'machine_or_tool', 'objective', 'target_audience', 'level', 'prerequisites', 'safety_equipment', 'introduction_script', 'conclusion_script'],
                    'properties' => [
                        'title' => ['type' => 'string'],
                        'subject' => ['type' => 'string'],
                        'machine_or_tool' => ['type' => 'string'],
                        'objective' => ['type' => 'string'],
                        'target_audience' => ['type' => 'string'],
                        'level' => ['type' => 'string', 'enum' => ['beginner', 'intermediate', 'advanced']],
                        'prerequisites' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'safety_equipment' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'introduction_script' => ['type' => 'string'],
                        'conclusion_script' => ['type' => 'string'],
                    ],
                ],
                'steps' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => [
                            'step_no', 'title', 'start_ms', 'end_ms', 'key_moment_ms',
                            'gesture_detail', 'visual_check', 'audio_cues', 'warnings',
                            'narration_script', 'keep_original_audio', 'annotation_targets',
                        ],
                        'properties' => [
                            'step_no' => ['type' => 'integer'],
                            'title' => ['type' => 'string'],
                            'start_ms' => ['type' => 'integer'],
                            'end_ms' => ['type' => 'integer'],
                            'key_moment_ms' => ['type' => 'integer'],
                            'gesture_detail' => ['type' => 'string'],
                            'visual_check' => ['type' => 'string'],
                            'audio_cues' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'additionalProperties' => false,
                                    'required' => ['at_ms', 'sound', 'meaning'],
                                    'properties' => [
                                        'at_ms' => ['type' => 'integer'],
                                        'sound' => ['type' => 'string'],
                                        'meaning' => ['type' => 'string'],
                                    ],
                                ],
                            ],
                            'warnings' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'narration_script' => ['type' => 'string'],
                            'keep_original_audio' => ['type' => 'boolean'],
                            'annotation_targets' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'additionalProperties' => false,
                                    'required' => ['type', 'at_ms', 'x', 'y', 'label'],
                                    'properties' => [
                                        'type' => ['type' => 'string', 'enum' => ['arrow', 'callout', 'spotlight', 'zoom', 'blur']],
                                        'at_ms' => ['type' => 'integer'],
                                        'x' => ['type' => 'number'],
                                        'y' => ['type' => 'number'],
                                        'label' => ['type' => 'string'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                'audio_highlights' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['at_ms', 'end_ms', 'kind', 'description', 'pedagogical_importance'],
                        'properties' => [
                            'at_ms' => ['type' => 'integer'],
                            'end_ms' => ['type' => 'integer'],
                            'kind' => ['type' => 'string', 'enum' => ['mechanical_click', 'motor_tone', 'hesitation', 'verbal_warning', 'beep', 'other']],
                            'description' => ['type' => 'string'],
                            'pedagogical_importance' => ['type' => 'string'],
                        ],
                    ],
                ],
                'errors_and_pitfalls' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['at_ms', 'severity', 'description', 'correction'],
                        'properties' => [
                            'at_ms' => ['type' => 'integer'],
                            'severity' => ['type' => 'string', 'enum' => ['critical', 'warning', 'tip']],
                            'description' => ['type' => 'string'],
                            'correction' => ['type' => 'string'],
                        ],
                    ],
                ],
                'quiz' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['type', 'prompt', 'choices', 'answers', 'explanation', 'grounded_at_ms'],
                        'properties' => [
                            'type' => ['type' => 'string', 'enum' => ['single', 'multiple', 'true_false']],
                            'prompt' => ['type' => 'string'],
                            'choices' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'answers' => ['type' => 'array', 'items' => ['type' => 'integer']],
                            'explanation' => ['type' => 'string'],
                            'grounded_at_ms' => ['type' => 'integer'],
                        ],
                    ],
                ],
                'montage_notes' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['recommended_audio_mode', 'cut_suggestions', 'source_captions'],
                    'properties' => [
                        'recommended_audio_mode' => ['type' => 'string', 'enum' => ['duck_with_cues', 'voiceover_only', 'keep_original']],
                        'source_captions' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'required' => ['start_ms', 'end_ms', 'text'],
                                'properties' => [
                                    'start_ms' => ['type' => 'integer'],
                                    'end_ms' => ['type' => 'integer'],
                                    'text' => ['type' => 'string'],
                                ],
                            ],
                        ],
                        'cut_suggestions' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'required' => ['start_ms', 'end_ms', 'reason'],
                                'properties' => [
                                    'start_ms' => ['type' => 'integer'],
                                    'end_ms' => ['type' => 'integer'],
                                    'reason' => ['type' => 'string'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Renders a structured JSON dossier into crisp French Markdown stored on the attachment
     * and readable by the chat agent & creator.
     *
     * @param array<string,mixed> $dossier
     */
    public static function renderMarkdown(array $dossier, string $mode): string
    {
        if ($mode === VideoVisionJobEntity::MODE_QA) {
            return self::renderQaMarkdown($dossier);
        }

        if ($mode === VideoVisionJobEntity::MODE_ANALYZE) {
            return self::renderAnalyzeMarkdown($dossier);
        }

        $s = is_array($dossier['summary'] ?? null) ? $dossier['summary'] : [];
        $lines = [];
        $title = trim((string) ($s['title'] ?? 'Dossier de visionnage formation'));
        $lines[] = "# {$title}";
        $lines[] = '';
        $lines[] = '## Synthèse';
        if (!empty($s['subject'])) {
            $lines[] = '- **Sujet** : ' . $s['subject'];
        }
        if (!empty($s['machine_or_tool'])) {
            $lines[] = '- **Machine / Outil** : ' . $s['machine_or_tool'];
        }
        if (!empty($s['objective'])) {
            $lines[] = '- **Objectif pédagogique** : ' . $s['objective'];
        }
        if (!empty($s['target_audience'])) {
            $lines[] = '- **Public** : ' . $s['target_audience'];
        }
        if (!empty($s['safety_equipment']) && is_array($s['safety_equipment'])) {
            $lines[] = '- **EPI / Sécurité** : ' . implode(', ', $s['safety_equipment']);
        }
        if (!empty($s['prerequisites']) && is_array($s['prerequisites'])) {
            $lines[] = '- **Prérequis** : ' . implode(', ', $s['prerequisites']);
        }

        if (!empty($s['introduction_script'])) {
            $lines[] = '';
            $lines[] = '### Script d’introduction (voix off)';
            $lines[] = (string) $s['introduction_script'];
        }

        $steps = is_array($dossier['steps'] ?? null) ? $dossier['steps'] : [];
        if ($steps !== []) {
            $lines[] = '';
            $lines[] = '## Découpage en étapes (' . count($steps) . ')';
            foreach ($steps as $st) {
                if (!is_array($st)) {
                    continue;
                }
                $no = (int) ($st['step_no'] ?? 0);
                $stTitle = (string) ($st['title'] ?? "Étape {$no}");
                $start = self::msToClock((int) ($st['start_ms'] ?? 0));
                $end = self::msToClock((int) ($st['end_ms'] ?? 0));
                $keyAt = self::msToClock((int) ($st['key_moment_ms'] ?? ($st['start_ms'] ?? 0)));
                $lines[] = '';
                $lines[] = "### Étape {$no} — {$stTitle} ({$start} → {$end} · moment clé : {$keyAt})";
                if (!empty($st['gesture_detail'])) {
                    $lines[] = '- **Geste précis** : ' . $st['gesture_detail'];
                }
                if (!empty($st['visual_check'])) {
                    $lines[] = '- **Repère visuel** : ' . $st['visual_check'];
                }
                if (!empty($st['audio_cues']) && is_array($st['audio_cues'])) {
                    $cues = array_map(
                        static fn(array $c): string => self::msToClock((int) ($c['at_ms'] ?? 0)) . ' — ' . ($c['sound'] ?? '') . ' (' . ($c['meaning'] ?? '') . ')',
                        array_filter($st['audio_cues'], 'is_array'),
                    );
                    if ($cues !== []) {
                        $lines[] = '- **Signaux sonores** : ' . implode(' ; ', $cues);
                    }
                }
                if (!empty($st['warnings']) && is_array($st['warnings'])) {
                    $lines[] = '- **Points de vigilance** : ' . implode(' ; ', $st['warnings']);
                }
                if (!empty($st['narration_script'])) {
                    $lines[] = '- **Script voix off** : « ' . $st['narration_script'] . ' »';
                }
                if (!empty($st['annotation_targets']) && is_array($st['annotation_targets'])) {
                    $ann = array_map(
                        static fn(array $a): string => sprintf(
                            '%s à %s (x=%.2f, y=%.2f) : %s',
                            (string) ($a['type'] ?? 'callout'),
                            self::msToClock((int) ($a['at_ms'] ?? 0)),
                            (float) ($a['x'] ?? 0.5),
                            (float) ($a['y'] ?? 0.5),
                            (string) ($a['label'] ?? ''),
                        ),
                        array_filter($st['annotation_targets'], 'is_array'),
                    );
                    if ($ann !== []) {
                        $lines[] = '- **Annotations proposées** : ' . implode(' | ', $ann);
                    }
                }
            }
        }

        $audio = is_array($dossier['audio_highlights'] ?? null) ? $dossier['audio_highlights'] : [];
        if ($audio !== []) {
            $lines[] = '';
            $lines[] = '## Repères sonores clés';
            foreach ($audio as $a) {
                if (!is_array($a)) {
                    continue;
                }
                $lines[] = sprintf(
                    '- **%s → %s** `[%s]` : %s — *%s*',
                    self::msToClock((int) ($a['at_ms'] ?? 0)),
                    self::msToClock((int) ($a['end_ms'] ?? ($a['at_ms'] ?? 0))),
                    (string) ($a['kind'] ?? 'other'),
                    (string) ($a['description'] ?? ''),
                    (string) ($a['pedagogical_importance'] ?? ''),
                );
            }
        }

        $errors = is_array($dossier['errors_and_pitfalls'] ?? null) ? $dossier['errors_and_pitfalls'] : [];
        if ($errors !== []) {
            $lines[] = '';
            $lines[] = '## Erreurs & points de vigilance';
            foreach ($errors as $err) {
                if (!is_array($err)) {
                    continue;
                }
                $lines[] = sprintf(
                    '- **%s** `[%s]` : %s → **Correction** : %s',
                    self::msToClock((int) ($err['at_ms'] ?? 0)),
                    (string) ($err['severity'] ?? 'warning'),
                    (string) ($err['description'] ?? ''),
                    (string) ($err['correction'] ?? ''),
                );
            }
        }

        $quiz = is_array($dossier['quiz'] ?? null) ? $dossier['quiz'] : [];
        if ($quiz !== []) {
            $lines[] = '';
            $lines[] = '## Quiz proposé (' . count($quiz) . (count($quiz) === 1 ? ' question)' : ' questions)');
            foreach ($quiz as $i => $q) {
                if (!is_array($q)) {
                    continue;
                }
                $lines[] = sprintf(
                    '%d. **%s** *(ancré à %s)*',
                    $i + 1,
                    (string) ($q['prompt'] ?? ''),
                    self::msToClock((int) ($q['grounded_at_ms'] ?? 0)),
                );
                foreach ((array) ($q['choices'] ?? []) as $ci => $choice) {
                    $ok = in_array($ci, (array) ($q['answers'] ?? []), true) ? ' ✓' : '';
                    $lines[] = "   - {$choice}{$ok}";
                }
                if (!empty($q['explanation'])) {
                    $lines[] = '   *Explication : ' . $q['explanation'] . '*';
                }
            }
        }

        if (!empty($s['conclusion_script'])) {
            $lines[] = '';
            $lines[] = '### Script de conclusion (voix off)';
            $lines[] = (string) $s['conclusion_script'];
        }

        $montage = is_array($dossier['montage_notes'] ?? null) ? $dossier['montage_notes'] : [];
        if ($montage !== []) {
            $lines[] = '';
            $lines[] = '## Recommandations de montage';
            $lines[] = '- **Mode audio recommandé** : `' . (string) ($montage['recommended_audio_mode'] ?? 'duck_with_cues') . '`';
            foreach ((array) ($montage['cut_suggestions'] ?? []) as $cut) {
                if (!is_array($cut)) {
                    continue;
                }
                $lines[] = sprintf(
                    '- **Coupe suggérée** %s → %s : %s',
                    self::msToClock((int) ($cut['start_ms'] ?? 0)),
                    self::msToClock((int) ($cut['end_ms'] ?? 0)),
                    (string) ($cut['reason'] ?? ''),
                );
            }
        }

        return implode("\n", $lines);
    }

    /** @param array<string,mixed> $dossier */
    private static function renderAnalyzeMarkdown(array $dossier): string
    {
        $s = is_array($dossier['summary'] ?? null) ? $dossier['summary'] : [];
        $lines = ['# ' . trim((string) ($s['title'] ?? 'Analyse vidéo')), ''];
        if (!empty($s['overview'])) {
            $lines[] = (string) $s['overview'];
            $lines[] = '';
        }
        if (!empty($s['key_takeaways']) && is_array($s['key_takeaways'])) {
            $lines[] = '## Points clés';
            foreach ($s['key_takeaways'] as $t) {
                $lines[] = '- ' . $t;
            }
            $lines[] = '';
        }
        $timeline = is_array($dossier['timeline'] ?? null) ? $dossier['timeline'] : [];
        if ($timeline !== []) {
            $lines[] = '## Chronologie détaillée';
            foreach ($timeline as $ev) {
                if (!is_array($ev)) {
                    continue;
                }
                $lines[] = sprintf(
                    '- **%s → %s** (clé %s) — **%s** : %s *(Son : %s)*',
                    self::msToClock((int) ($ev['start_ms'] ?? 0)),
                    self::msToClock((int) ($ev['end_ms'] ?? 0)),
                    self::msToClock((int) ($ev['key_moment_ms'] ?? ($ev['start_ms'] ?? 0))),
                    (string) ($ev['title'] ?? ''),
                    (string) ($ev['visual_observation'] ?? ''),
                    (string) ($ev['audio_observation'] ?? '—'),
                );
            }
            $lines[] = '';
        }
        $findings = is_array($dossier['findings'] ?? null) ? $dossier['findings'] : [];
        if ($findings !== []) {
            $lines[] = '## Constats & alertes';
            foreach ($findings as $f) {
                if (!is_array($f)) {
                    continue;
                }
                $lines[] = sprintf(
                    '- **%s** `[%s]` (%s) : %s → %s',
                    self::msToClock((int) ($f['at_ms'] ?? 0)),
                    (string) ($f['severity'] ?? 'info'),
                    (string) ($f['category'] ?? 'observation'),
                    (string) ($f['description'] ?? ''),
                    (string) ($f['suggestion'] ?? ''),
                );
            }
        }

        return implode("\n", $lines);
    }

    /** @param array<string,mixed> $dossier */
    private static function renderQaMarkdown(array $dossier): string
    {
        $title = trim((string) ($dossier['title'] ?? 'Contrôle qualité vidéo'));
        $score = max(0, min(100, (int) ($dossier['overall_score'] ?? 0)));
        $verdict = self::qaVerdictLabel((string) ($dossier['verdict'] ?? 'minor_fixes'));

        $lines = [
            "# Contrôle qualité : {$title}",
            '',
            "**Note globale** : {$score}/100 ({$verdict})",
        ];

        $summary = trim((string) ($dossier['summary'] ?? ''));
        if ($summary !== '') {
            $lines[] = '';
            $lines[] = $summary;
        }

        $checks = [
            'Synchronisation image et voix' => trim((string) ($dossier['sync_check'] ?? '')),
            'Qualité visuelle et cadrage' => trim((string) ($dossier['visual_check'] ?? '')),
            'Qualité audio' => trim((string) ($dossier['audio_check'] ?? '')),
        ];
        $lines[] = '';
        $lines[] = '## Bilan par axe';
        foreach ($checks as $label => $text) {
            if ($text !== '') {
                $lines[] = "- **{$label}** : {$text}";
            }
        }

        $issues = is_array($dossier['issues'] ?? null) ? array_values(array_filter($dossier['issues'], 'is_array')) : [];
        $lines[] = '';
        if ($issues === []) {
            $lines[] = '## Défauts détectés';
            $lines[] = 'Aucun défaut bloquant ou visuel détecté sur la durée de la vidéo.';
        } else {
            $lines[] = '## Défauts détectés (' . count($issues) . ')';
            foreach ($issues as $issue) {
                $start = self::msToClock((int) ($issue['at_ms'] ?? 0));
                $endMs = (int) ($issue['end_ms'] ?? 0);
                $span = $endMs > (int) ($issue['at_ms'] ?? 0)
                    ? "{$start} → " . self::msToClock($endMs)
                    : $start;
                $sev = self::qaSeverityLabel((string) ($issue['severity'] ?? 'minor'));
                $cat = self::qaCategoryLabel((string) ($issue['category'] ?? 'visual'));
                $desc = trim((string) ($issue['description'] ?? ''));
                $fix = trim((string) ($issue['fix_suggestion'] ?? ''));
                $line = "- **{$span}** [{$sev} · {$cat}] : {$desc}";
                if ($fix !== '') {
                    $line .= " Correction : {$fix}";
                }
                $lines[] = $line;
            }
        }

        $strengths = is_array($dossier['strengths'] ?? null)
            ? array_values(array_filter(
                array_map(static fn(mixed $s): string => is_string($s) ? trim($s) : '', $dossier['strengths']),
                static fn(string $s): bool => $s !== '',
            ))
            : [];
        if ($strengths !== []) {
            $lines[] = '';
            $lines[] = '## Points forts';
            foreach ($strengths as $st) {
                $lines[] = '- ' . trim($st);
            }
        }

        return implode("\n", $lines);
    }

    public static function qaVerdictLabel(string $verdict): string
    {
        return match ($verdict) {
            'ready' => 'Prête à diffuser',
            'needs_rework' => 'À retravailler',
            default => 'Corrections mineures conseillées',
        };
    }

    public static function qaSeverityLabel(string $severity): string
    {
        return match ($severity) {
            'critical' => 'Critique',
            'major' => 'Majeur',
            default => 'Mineur',
        };
    }

    public static function qaCategoryLabel(string $category): string
    {
        return match ($category) {
            'sync' => 'Synchro',
            'timing' => 'Rythme / transitions',
            'visual' => 'Visuel',
            'audio' => 'Audio',
            'subtitles' => 'Sous-titres',
            'overlay' => 'Habillage / repères',
            'framing' => 'Cadrage / zoom',
            default => $category,
        };
    }

    private static function qaPrompt(string $measures, string $transcript, string $extra, bool $nativeAudio): string
    {
        $audioNote = $nativeAudio
            ? "Tu écoutes directement la piste audio native de la vidéo : vérifie la clarté de la voix off, les coupures, les silences anormaux, le volume relatif entre voix et musique ou son terrain, et la synchronisation exacte entre ce qui est dit et ce qui est affiché à l'écran."
            : 'Transcription automatique : ' . (trim($transcript) === '' ? '(aucune)' : mb_substr(trim($transcript), 0, 50_000));

        return <<<TXT
            Tu es un directeur qualité vidéo exigeant et pragmatique. Ta mission : visionner et écouter l'intégralité de cette vidéo montée (tutoriel logiciel, vidéo 2D ou film) comme un vrai spectateur, puis rendre un rapport d'audit précis, factuel et directement actionnable.

            Utilise le zoom temporel sur chaque transition, carton d'intro ou d'outro, apparition de texte, zoom caméra, sous-titre ou moment où l'image semble figée.
            Ne devine rien et n'invente aucun défaut : si la vidéo est propre, dis-le clairement avec une note élevée et une liste `issues` vide ou courte.

            Mesures exactes ffmpeg : {$measures}
            {$audioNote}{$extra}

            Vérifie systématiquement ces quatre axes :
            1. Synchronisation image / voix (`sync`, `timing`) : ce que dit la voix correspond-il bien à l'action affichée au même instant ? Les cartons d'intro et de fin arrivent-ils au bon moment (jamais trop tôt sur une étape encore commentée) ? Y a-t-il des gels d'image trop longs, des coupes brutales ou des images noires ?
            2. Lisibilité visuelle et cadrage (`visual`, `framing`) : les textes, menus, boutons et chiffres sont-ils nets et lisibles ? Y a-t-il un texte tronqué, qui déborde, ou qui se chevauche ? Les zooms cadrent-ils bien la zone utile ?
            3. Sous-titres et habillage (`subtitles`, `overlay`) : les sous-titres suivent-ils la voix sans décalage ni coupure ? Y a-t-il un cadre, un badge ou une flèche mal placé ou parasite qui masque l'interface ?
            4. Qualité audio (`audio`) : voix fluide et intelligible, pas de phrase coupée, pas de souffle ou saturation, bon équilibre si musique ou son ambiant.

            Barème pour `overall_score` (0 à 100) et `verdict` :
            - 85 à 100 (`ready`) : prête à être publiée aux apprenants, aucun défaut gênant.
            - 60 à 84 (`minor_fixes`) : globalement bonne mais quelques retouches ciblées l'amélioreraient nettement.
            - 0 à 59 (`needs_rework`) : défaut majeur de synchro, d'audio, de cadrage ou de texte qui nuit à la compréhension.

            Règles de rédaction :
            - Réponds en français clair, direct et naturel, au format JSON strict conforme au schéma.
            - Donne pour chaque défaut dans `issues` les millisecondes exactes (`at_ms`, `end_ms`), la gravité (`critical`, `major`, `minor`), la catégorie, un constat précis et une `fix_suggestion` concrète.
            - N'utilise pas de tiret cadratin dans tes textes et ne nomme aucun outil technique ni fournisseur d'IA.
            TXT;
    }

    private static function trainingPrompt(string $measures, string $transcript, string $extra, bool $nativeAudio, string $format): string
    {
        $audioNote = $nativeAudio
            ? "Tu écoutes directement la piste audio native de la vidéo : repère non seulement les paroles, mais aussi le ton, les hésitations, les clics mécaniques, changements de bruit moteur, bips d'alerte ou silences significatifs."
            : 'Transcription automatique (peut contenir des erreurs) : ' . (trim($transcript) === '' ? '(aucune)' : mb_substr(trim($transcript), 0, 50_000));

        return <<<TXT
            Tu es un ingénieur pédagogique expert en gestes métiers, machines, logiciels et sécurité opérationnelle.
            Regarde et écoute attentivement TOUTE la vidéo fournie. Utilise le zoom temporel (cadence plus élevée) sur chaque geste technique fin, manipulation précise, affichage critique ou signal sonore clé pour ne rien manquer.
            Ne devine jamais ce qui n'est ni visible ni audible.

            Mesures exactes ffmpeg : {$measures}
            {$audioNote}{$extra}

            Produis un dossier de formation complet en français, au format JSON strict conforme au schéma demandé :
            1. `summary` : titre accrocheur, sujet, machine/outil, objectif opérationnel, public cible, niveau, prérequis, EPI/équipements de sécurité visibles ou requis, script d'introduction et de conclusion pour la voix off.
            2. `steps` : découpage en décisions ou actions chronologiques (`start_ms`, `end_ms`, et `key_moment_ms` = milliseconde EXACTE où le geste fin ou l'état clé est le plus lisible pour en tirer une capture haute définition). Pour chaque étape :
               - `gesture_detail` : décris le geste concret ou la décision à prendre. Ne transforme pas les changements de cadrage, de couleur ou de plan en étapes.
               - Une consigne orale s’applique à la situation de l’apprenant. Distingue un objectif de la direction, du moyen ou du repère qui l’indique.
               - `visual_check` : comment l'apprenant vérifie visuellement que l'étape est réussie.
               - `audio_cues` : tout bruit utile (clic d'enclenchement, régime moteur, bip, consigne orale marquante) avec `at_ms`.
               - `warnings` : erreurs observées, risques sécurité ou pièges fréquents.
               - `narration_script` : 1 à 2 phrases fluides, directes et pédagogiques pour la voix off (prêtes à être lues à l'oral).
               - `keep_original_audio` : `true` si le son d'origine de cette étape contient un signal sonore utile à préserver au montage.
               - `annotation_targets` : 0 à 2 repères visuels pertinents (`arrow`, `callout`, `spotlight`, `zoom`, `blur`) avec coordonnées normalisées `x` et `y` dans [0, 1] à l'instant `at_ms`.
            3. `audio_highlights` : liste consolidée des signaux sonores pédagogiques ou hésitations notables (`at_ms`, `end_ms`, `kind`, `description`, `pedagogical_importance`).
               Ne répète pas la transcription, les pauses ordinaires ni le timbre de la voix dans ces repères. Laisse la liste vide en l’absence de signal utile distinct de la parole.
            4. `errors_and_pitfalls` : pièges concrets avec une action corrective concise. Distingue une erreur filmée d’un risque possible. Évite le commentaire sur la réalisation, les avertissements génériques et les phrases comme « aucune erreur observée ». Un prérequis est une compétence ou un équipement nécessaire avant de commencer. Pas de prérequis de pure forme.
            5. `quiz` : teste des décisions utiles en situation. Évite les reformulations d’une même question, les distracteurs absurdes et les questions sur la réalisation vidéo. Indique la raison de la bonne décision. Chaque option est distincte et non vide. Pour `answers`, fournis les indices valides de `choices` à partir de zéro. Une seule réponse juste pour single. Si true_false, utilise les choix Vrai et Faux dans cet ordre.
            6. `montage_notes.source_captions` : si keep_original, retranscris mot pour mot les paroles audibles dans leur langue originale avec les horodatages de chaque phrase (millisecondes, sans chevauchement, 80 signes maximum par segment). Aucun texte seulement visible, aucun commentaire inventé, tableau vide si pas de voix audible ou pour les autres modes.
            `montage_notes` : mode audio conseillé (`duck_with_cues` si des sons machine/clics comptent, `voiceover_only` si seul le commentaire compte, `keep_original` si la voix du formateur est déjà excellente) + coupes suggérées (temps morts, hésitations, erreurs).

            Contraintes de longueur. {$format}
            Pour les rappels courts, garde une formulation autonome et précise avec le geste ET son résultat. Nomme chaque repère et chaque exception utile. La voix off doit tenir dans le temps disponible. Un contrôle visuel décrit un indice supplémentaire ou reste vide. Conserve les avertissements présents, sans en inventer. Si le commentaire de l’étape exprime déjà le risque et la conduite à tenir, ne recopie pas cette phrase dans les avertissements de l’étape. Réserve ce champ à un complément utile attesté par la source. Si la source contient un commentaire clair et complet, garde-le avec ses sons et ses sous-titres complets.
            Ne nomme aucun outil technique ni aucun fournisseur d'IA dans tes textes.
            TXT;
    }

    private static function analyzePrompt(string $measures, string $transcript, string $extra, bool $nativeAudio): string
    {
        $audioNote = $nativeAudio
            ? "Tu écoutes directement la piste audio native : analyse les paroles, le ton, les hésitations et les bruits d'ambiance ou mécaniques."
            : 'Transcription automatique : ' . (trim($transcript) === '' ? '(aucune)' : mb_substr(trim($transcript), 0, 50_000));

        return <<<TXT
            Regarde et écoute attentivement toute la vidéo fournie. Zoome temporellement sur les gestes fins, détails visuels ou événements sonores critiques.
            Ne rien inventer : décris uniquement ce qui est observé ou entendu.

            Mesures exactes ffmpeg : {$measures}
            {$audioNote}{$extra}

            Produis une analyse structurée en français au format JSON strict : résumé, chronologie détaillée (`start_ms`, `end_ms`, `key_moment_ms`, observations visuelles et audio), moments audio notables, constats/anomalies/erreurs avec gravité et recommandations concrètes.
            Ne nomme aucun outil technique ni aucun fournisseur d'IA.
            TXT;
    }

    private static function referencePrompt(string $measures, string $transcript, string $extra, bool $nativeAudio): string
    {
        $heard = $nativeAudio
            ? '(tu écoutes directement le son natif de la vidéo ; transcris les paroles et décris fidèlement la musique, les bruitages et les silences)'
            : (trim($transcript) === '' ? '(rien, ou pas de transcription)' : mb_substr(trim($transcript), 0, 60_000));

        return <<<TXT
            Regarde et écoute toute la vidéo jointe, puis écris sa fiche de référence. Un autre modèle et un atelier de films
            vont travailler à partir de cette seule fiche, sans voir la vidéo : elle doit tout dire, exactement, sans rien inventer.
            Ce qui ne se voit pas ou ne s'entend pas n'y figure pas ; ce qui est incertain est marqué « (incertain) ».

            Mesures exactes faites avant toi par ffmpeg, à respecter : {$measures}
            Audio / paroles : {$heard}{$extra}

            Écris en français, en Markdown, ces sections dans cet ordre, les temps en m:ss.d :
            ## Résumé — le sujet, le public, l'intention, en trois phrases.
            ## Plans — un tableau : | # | Début | Fin | Cadrage | Mouvement de caméra | Ce qu'on voit | Texte à l'écran (mot pour mot) | Transition vers le suivant |. Un plan par intervalle entre deux coupes mesurées ; scinde un plan si un changement net a échappé à la mesure, n'en fusionne jamais.
            ## Paroles — chaque phrase dite, mot pour mot, avec son temps et qui parle (voix off, personne à l'écran).
            ## Son — la musique (genre, tempo approximatif en BPM, changements et moments forts, avec leurs temps), les bruitages, les silences.
            ## Style visuel — la palette (codes hexadécimaux), la lumière, la typographie (famille ressemblante, graisse, taille relative, couleur, place, animation des textes), les graphismes, les logos, le format.
            ## Rythme et montage — la durée moyenne des plans, les accélérations, les raccords, les effets.
            ## Structure — l'accroche, le développement, l'appel à l'action, avec leurs temps.
            ## Pour s'en inspirer — 5 à 10 consignes concrètes pour refaire une vidéo dans ce style, sur un autre sujet.
            Ne nomme aucun outil ni aucune entreprise qui aurait servi à analyser la vidéo.
            TXT;
    }
}
