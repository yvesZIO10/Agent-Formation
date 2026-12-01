<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\Captions;
use Agent\Application\MediaPlayback;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Ai\Application\Voice\Voices;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Domain\Entities\TutorialEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Modular scene-by-scene studio motion tool: lets Claude devote 250–450 lines of rich
 * Dribbble/Apple/Prompt-Motion craft to EVERY SINGLE SCENE in isolation (zero CSS/JS collisions,
 * zero max_tokens truncation, surgical 1-scene edits, 60 fps default, and millisecond-exact studio SFX).
 *
 * When `finalize: true` is passed on the last scene (or after editing a single scene), the server
 * assembles all scenes into one continuous orchestrator, runs `qa-audit.mjs` on every scene, and
 * returns all rendered PNG frames via Vision + the structured QA report before `render_2d_video`.
 */
final class Draft2dSceneTool extends TrainingTool
{
    public const MAX_SCENES = 12;
    public const TRANSITIONS = ['push_left', 'push_up', 'clock_wipe', 'wipe_left', 'wipe_up', 'circle_reveal', 'zoom_in', 'morph_flash', 'cut'];
    public const SFX_KINDS = ['click', 'pop', 'whoosh', 'swoosh', 'chime', 'success', 'typing', 'tick'];

    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private MediaPlayback $playback,
        private Voices $voices,
        private EntityManagerInterface $em,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'draft_2d_scene';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Construit (ou retouche chirurgicalement) UNE SEULE SCÈNE ultra-détaillée (250–450 lignes de vrai craft studio : physique de ressorts `vendor/motion-physics.js`, micro-interactions curseur, ombres multicouches, courbes, typographie cinétique, schémas vivants, 60 ips + bruitages SFX synchronisés) d'un film animé modulaire. "
                . "UTILISE CET OUTIL EN PRIORITÉ (au lieu de tout entasser dans un seul gros HTML) dès qu'un film comporte 3 scènes ou plus : **APPELLE OBLIGATOIREMENT UN SEUL `draft_2d_scene` PAR TOUR (JAMAIS plusieurs `draft_2d_scene` en parallèle dans une même réponse, sinon le JSON dépasse la limite !)** — envoie la scène 1 (`finalize: false`), attends le retour instantané, puis la scène 2 (`finalize: false`), …, jusqu'à la dernière scène avec `finalize: true`. "
                . "Avantages majeurs : 5× plus de richesse visuelle par scène, zéro dépassement de longueur même en Opus 5.5 Moyen, zéro collision CSS/JS entre scènes, et si le contrôle Vision repère un défaut sur la scène 3 tu ne corriges QUE la scène 3 (`scene_number: 3, finalize: true`). "
                . "Ne mentionne jamais les noms techniques du moteur au créateur.",
            'input_schema' => $this->schema([
                'title' => ['type' => 'string', 'description' => 'Titre global du film (requis à la scène 1, optionnel ensuite).'],
                'scene_number' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_SCENES, 'description' => 'Numéro de la scène (1, 2, 3…). Rappeler le même numéro remplace chirurgicalement uniquement cette scène.'],
                'scene_title' => ['type' => 'string', 'description' => 'Titre court de cette scène (pour les chapitres).'],
                'duration_seconds' => ['type' => 'number', 'minimum' => 2, 'maximum' => 60, 'description' => 'Durée estimée de cette scène en secondes (ajustée automatiquement à la durée exacte de sa voix off).'],
                'voice_text' => ['type' => 'string', 'description' => 'Texte lu par la voix off pendant cette scène : français parlé chaleureux de vrai formateur humain, naturel, fluide, jamais robotique ni en liste sèche.'],
                'html' => ['type' => 'string', 'description' => 'Document HTML complet 1920x1080 AUTONOME pour CETTE SEULE SCÈNE (`data-composition-id="main"`, `data-start="0"`, `data-duration="N"`, `data-width="1920"`, `data-height="1080"`, aucune URL externe). '
                    . 'TIMING LOCAL ULTRA-SIMPLE (ZÉRO BUG MS/S) : l\'orchestrateur appelle `window.__timelines["main"].seek(localSec)` avec `localSec` en SECONDES de `0` à `var D = window.__SCENE_DURATION || N;`. Anime tout de `0` à `D` en continu (entrées échelonnées de `0` à `0.72 * D`, mouvement caméra/micro-animations continu jusqu\'à `D`). '
                    . 'NIVEAU PROMPT-MOTION / APPLE / STRIPE / AGENCE : '
                    . '1) Consacre toute la richesse à CETTE scène (250–450 lignes) : un sujet héros massif (≥ 60 % de l\'écran), ombres 3 couches réalistes, micro-interactions physiques (curseur qui se déplace et clique, barre liquide `Motion.dualSpring`, compteurs animés, courbes vectorielles qui se dessinent). '
                    . '2) RÈGLE « SHOW, DON\'T TELL » : la voix explique, l\'écran MONTRE une action concrète en direct (max 5–7 mots de titre, ZÉRO liste à puces `01/02/03`, ZÉRO gros rond décoratif vide, ZÉRO slide PowerPoint). Varie radicalement le cadrage et la couleur de fond d\'une scène à l\'autre ! '
                    . '3) Physique de ressorts analytiques via `<script src="vendor/motion-physics.js"></script>` (`Motion.spring`, `Motion.multiSpring`, `Motion.dualSpring`, `Motion.remap`, `Motion.staggerAsym`), zéro transition CSS, zéro `will-change` sur du texte zoomé. Chiffres en `white-space: nowrap; font-variant-numeric: tabular-nums;`, bande basse de 130 px libre pour les sous-titres. '
                    . '4) Librairies locales disponibles dans la scène : `vendor/motion-physics.js`, `vendor/anime.min.js`, `vendor/three.min.js`, `vendor/lucide.min.js`, `vendor/open-peeps.js`, `vendor/studio-kit.css`, `logo.png`. '
                    . '5) **INCRUSTATION MÉDIAS IA** : '
                    . '• **Images IA (`generate_scene_images` → `assets/<nom>.png`)** : affiche `<img src="assets/nom.png" style="width:100%;height:100%;object-fit:cover;">` dans une carte arrondie, un écran partagé ou un fond avec léger zoom Ken Burns + voile sombre. '
                    . '• **Vidéos IA (`generate_scene_videos` → `assets/<nom>.mp4`)** : pour un fond cinéma plein écran, passe `video_asset: "assets/nom.mp4"`, mets `html, body { background: transparent; }`, ajoute un voile dégradé sombre (`linear-gradient`) pour la lisibilité et anime tes titres/cartes par-dessus. Pour un encart vidéo dans un cadre arrondi / écran partagé / mockup, passe `video_asset: "assets/nom.mp4"` ET place `<div data-ai-video="assets/nom.mp4" style="position:absolute; left:920px; top:140px; width:880px; height:640px; border-radius:28px;"></div>` dans le HTML (ajoute `data-layer="behind"` si tu veux des badges/textes HTML par-dessus cet encart transparent).'],
                'video_asset' => ['type' => 'string', 'description' => 'Chemin local d\'un plan vidéo IA ou clip produit (`capture_product_visual` / `import_media_to_project`) à incruster dans cette scène, ex. "assets/cap_demo.mp4".'],
                'video_assets' => [
                    'type' => 'array',
                    'maxItems' => 4,
                    'items' => ['type' => 'string'],
                    'description' => 'Jusqu\'à 4 clips vidéo locaux (`assets/*.mp4`) incrustés simultanément dans cette scène (chacun lié à son `<div data-ai-video="assets/..."></div>`).',
                ],
                'aspect_ratio' => ['type' => 'string', 'enum' => ['16:9', '1:1', '9:16', '4:5'], 'description' => 'Format du film modulaire : "16:9" (1920×1080 défaut), "1:1" (1440×1440), "9:16" (1080×1920), "4:5" (1080×1350).'],
                'width' => ['type' => 'integer', 'minimum' => 360, 'maximum' => 1920, 'description' => 'Largeur native en pixels (optionnel, 1920 par défaut).'],
                'height' => ['type' => 'integer', 'minimum' => 360, 'maximum' => 1920, 'description' => 'Hauteur native en pixels (optionnel, 1080 par défaut).'],
                'transition' => ['type' => 'string', 'enum' => self::TRANSITIONS, 'description' => 'Transition physique cinéma avec flou directionnel de mouvement (`push_left` whip-pan horizontal, `push_up` whip-tilt vertical, `clock_wipe` balayage radial, `wipe_left`, `wipe_up`, `circle_reveal`, `zoom_in`, `morph_flash`, `cut`). Jamais un simple fondu mou.'],
                'sfx' => [
                    'type' => 'array',
                    'maxItems' => 10,
                    'description' => 'Bruitages studio calés sur les actions clés de CETTE scène (clic curseur, apparition carte, validation, saisie clavier, compteur). Un `whoosh` discret est déjà ajouté automatiquement aux transitions.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'kind' => ['type' => 'string', 'enum' => self::SFX_KINDS, 'description' => 'Type de bruitage : click (clic curseur), pop (apparition élément), whoosh (grande transition), swoosh (glissement rapide), chime (révélation clé), success (validation finale), typing (frappe clavier), tick (compteur).'],
                            'at_ratio' => ['type' => 'number', 'minimum' => 0, 'maximum' => 0.98, 'description' => 'Moment dans la scène en proportion (0.0 à 0.98 de la durée réelle de la scène — recommandé car suit automatiquement la durée Audio-First !).'],
                            'at_s' => ['type' => 'number', 'minimum' => 0, 'maximum' => 60, 'description' => 'Alternative : moment en secondes depuis le début de la scène.'],
                            'volume' => ['type' => 'number', 'minimum' => 0.1, 'maximum' => 0.85, 'description' => 'Volume du bruitage (0.35 par défaut, subtil sous la voix).'],
                        ],
                        'required' => ['kind'],
                    ],
                ],
                'fps' => ['type' => 'integer', 'minimum' => 24, 'maximum' => 60, 'description' => 'Images par seconde (60 par défaut pour du 2D ultra-fluide façon Prompt Motion ; 30 si 3D WebGL lourde).'],
                'voice' => ['type' => 'string', 'description' => 'Identifiant de la voix off (ex. "marin").'],
                'tempo' => ['type' => 'number', 'minimum' => 0.75, 'maximum' => 1.5, 'description' => 'Rythme de la voix off (1 par défaut).'],
                'captions' => [
                    'type' => 'object',
                    'properties' => [
                        'size' => ['type' => 'string', 'enum' => array_keys(Captions::SIZES)],
                        'color' => ['type' => 'string'],
                        'plate' => ['type' => 'string', 'enum' => Captions::PLATES],
                        'position' => ['type' => 'string', 'enum' => Captions::POSITIONS],
                        'burned' => ['type' => 'boolean'],
                        'shown' => ['type' => 'boolean'],
                    ],
                ],
                'finalize' => ['type' => 'boolean', 'description' => 'false pendant l\'écriture des scènes intermédiaires (retour instantané), true sur la DERNIÈRE scène (ou après retouche d\'une scène) pour assembler le film, capturer toutes les scènes en Vision et exécuter l\'audit QA complet.'],
            ], ['scene_number', 'scene_title', 'duration_seconds', 'html']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $sceneNum = is_int($input['scene_number'] ?? null) ? $input['scene_number'] : 0;
        if ($sceneNum < 1 || $sceneNum > self::MAX_SCENES) {
            throw new RuntimeException('Le numéro de scène doit être compris entre 1 et ' . self::MAX_SCENES . '.');
        }
        $sceneTitle = is_string($input['scene_title'] ?? null) ? trim($input['scene_title']) : '';
        $dur = $input['duration_seconds'] ?? null;
        if ($sceneTitle === '' || !(is_int($dur) || is_float($dur)) || $dur < 2 || $dur > 60) {
            throw new RuntimeException('La scène doit indiquer un titre et une durée entre 2 et 60 secondes.');
        }
        $html = is_string($input['html'] ?? null) ? $input['html'] : '';
        Draft2dVideoTool::validateHtml($html);

        $transition = is_string($input['transition'] ?? null) && in_array($input['transition'], self::TRANSITIONS, true)
            ? $input['transition']
            : ($sceneNum === 1 ? 'cut' : 'wipe_left');
        $voiceText = is_string($input['voice_text'] ?? null) ? trim($input['voice_text']) : '';
        $videoAssets = [];
        $pushVideo = static function (string $raw) use (&$videoAssets): void {
            $candidate = strtolower(trim($raw));
            if (preg_match('/\Aassets\/[a-z0-9][a-z0-9_.-]{0,56}\.mp4\z/', $candidate) === 1 && !in_array($candidate, $videoAssets, true) && count($videoAssets) < 4) {
                $videoAssets[] = $candidate;
            }
        };
        if (is_string($input['video_asset'] ?? null)) {
            $pushVideo($input['video_asset']);
        }
        foreach (is_array($input['video_assets'] ?? null) ? $input['video_assets'] : [] as $va) {
            if (is_string($va)) {
                $pushVideo($va);
            }
        }
        if (preg_match_all('/data-ai-video\s*=\s*["\'](assets\/[a-z0-9][a-z0-9_.-]{0,56}\.mp4)["\']/i', $html, $vm) > 0) {
            foreach ($vm[1] as $found) {
                $pushVideo($found);
            }
        }
        $videoAsset = $videoAssets[0] ?? null;

        $sfx = [];
        foreach (is_array($input['sfx'] ?? null) ? array_slice($input['sfx'], 0, 10) : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $kind = is_string($item['kind'] ?? null) ? strtolower(trim($item['kind'])) : '';
            if (!in_array($kind, self::SFX_KINDS, true)) {
                continue;
            }
            $entry = ['kind' => $kind, 'volume' => isset($item['volume']) && (is_int($item['volume']) || is_float($item['volume'])) ? max(0.1, min(0.85, (float) $item['volume'])) : 0.36];
            if (isset($item['at_ratio']) && (is_int($item['at_ratio']) || is_float($item['at_ratio']))) {
                $entry['at_ratio'] = max(0.0, min(0.98, (float) $item['at_ratio']));
            } elseif (isset($item['at_s']) && (is_int($item['at_s']) || is_float($item['at_s']))) {
                $entry['at_s'] = max(0.0, min(60.0, (float) $item['at_s']));
            } else {
                $entry['at_ratio'] = 0.2;
            }
            $sfx[] = $entry;
        }

        $titleInput = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        $existingReq = $conversation->getTrainingRequest();
        $title = $titleInput !== ''
            ? mb_substr($titleInput, 0, Draft2dVideoTool::TITLE_MAX)
            : (($existingReq !== null && $existingReq->getSoftware() === TrainingSoftware::ANIMATION_2D && $existingReq->getTitle() !== null)
                ? $existingReq->getTitle()
                : $sceneTitle);

        $resolved = Studio2dProjects::ensure(
            $this->em,
            $this->playback,
            $conversation->getWorkspace(),
            $user,
            $conversation,
            $title,
            (int) round($dur * 1000),
            [['step' => 1, 'start_ms' => 0, 'end_ms' => (int) round($dur * 1000)]],
            updateTitleIfExisting: $titleInput !== '',
        );
        $request = $resolved['request'];
        $asset = $resolved['asset'];

        $narration = $asset->getNarration() ?? [];
        $edits = is_array($narration['edits'] ?? null) ? $narration['edits'] : [];
        if (isset($input['voice']) && is_string($input['voice'])) {
            $provider = $this->voices->current();
            if ($provider->isConfigured() && in_array($input['voice'], array_column($provider->voices(), 'id'), true)) {
                $edits['voice'] = $input['voice'];
            }
        }
        if (isset($input['tempo']) && (is_int($input['tempo']) || is_float($input['tempo']))) {
            $edits['tempo'] = max(0.75, min(1.5, (float) $input['tempo']));
        }
        if (is_array($input['captions'] ?? null)) {
            $edits['captions'] = Captions::read($input['captions']) + (is_array($edits['captions'] ?? null) ? $edits['captions'] : []);
        }

        $comp = is_array($narration['composition'] ?? null) ? $narration['composition'] : [];
        $modular = is_array($comp['modular_scenes'] ?? null) ? $comp['modular_scenes'] : [];
        $modular[(string) $sceneNum] = [
            'step' => $sceneNum,
            'title' => mb_substr($sceneTitle, 0, 120),
            'duration_ms' => (int) round($dur * 1000),
            'voice_text' => mb_substr($voiceText, 0, 1000),
            'html' => $html,
            'transition' => $transition,
            'sfx' => $sfx,
            'video_asset' => $videoAsset,
            'video_assets' => $videoAssets,
        ];
        uksort($modular, static fn(string $a, string $b): int => (int) $a <=> (int) $b);

        [$defW, $defH] = match ($input['aspect_ratio'] ?? null) {
            '1:1' => [1440, 1440],
            '9:16' => [1080, 1920],
            '4:5' => [1080, 1350],
            '16:9' => [1920, 1080],
            default => [(int) ($comp['width'] ?? 1920), (int) ($comp['height'] ?? 1080)],
        };
        $width = (isset($input['width']) && is_int($input['width']) ? max(360, min(1920, $input['width'])) : $defW) & ~1;
        $height = (isset($input['height']) && is_int($input['height']) ? max(360, min(1920, $input['height'])) : $defH) & ~1;

        // Rebuild ordered scenes list, chapters, total duration, and smart 60fps/30fps selection
        $scenes = [];
        $chapters = [];
        $cursorMs = 0;
        $hasHeavyMedia = false;
        foreach ($modular as $s) {
            $durMs = max(2000, (int) $s['duration_ms']);
            $step = (int) $s['step'];
            if (str_contains((string) $s['html'], 'WebGLRenderer') || !empty($s['video_asset']) || !empty($s['video_assets'])) {
                $hasHeavyMedia = true;
            }
            $scenes[] = [
                'step' => $step,
                'title' => (string) $s['title'],
                'start_ms' => $cursorMs,
                'end_ms' => $cursorMs + $durMs,
                'duration_ms' => $durMs,
                'voice_text' => (string) $s['voice_text'],
            ];
            $chapters[] = ['step' => $step, 'start_ms' => $cursorMs, 'end_ms' => $cursorMs + $durMs];
            $cursorMs += $durMs;
        }

        $requestedFps = isset($input['fps']) && is_int($input['fps']) ? max(24, min(60, $input['fps'])) : ($comp['fps'] ?? ($hasHeavyMedia ? 30 : 60));
        $fps = $hasHeavyMedia ? min(30, (int) $requestedFps) : (int) $requestedFps;

        $asset->update2dPlan($cursorMs, $chapters);
        $narration['edits'] = $edits;
        $narration['composition'] = [
            'modular_scenes' => $modular,
            'html' => '',
            'fps' => $fps,
            'width' => $width,
            'height' => $height,
            'duration_ms' => $cursorMs,
            'scenes' => $scenes,
        ];
        $asset->narrate($narration);

        $finalize = ($input['finalize'] ?? false) === true;
        if (!$finalize) {
            $this->em->flush();

            return [
                'saved' => true,
                'scene_number' => $sceneNum,
                'total_scenes_saved' => count($modular),
                'fps' => $fps,
                'sfx_count' => count($sfx),
                'next' => "Scène {$sceneNum} enregistrée. Passe maintenant à la scène suivante avec `draft_2d_scene` (et mets `finalize: true` sur la dernière scène pour lancer les aperçus + l'audit Vision).",
            ];
        }

        $asset->queueRetouch();
        $this->em->flush();

        // Wait briefly for media-worker to assemble, capture every scene, and run qa-audit.mjs
        $previewReady = false;
        if (!class_exists(\PHPUnit\Framework\TestCase::class, false)) {
            $deadline = microtime(true) + 50.0;
            while (microtime(true) < $deadline) {
                usleep(600_000);
                $this->em->refresh($asset);
                if ($asset->getRetouch() !== MediaAssetEntity::RENDER_PENDING) {
                    $previewReady = $asset->getRetouch() === MediaAssetEntity::RENDER_READY;
                    break;
                }
            }
        }

        if ($previewReady) {
            $preview = is_array($asset->getNarration()['preview'] ?? null) ? $asset->getNarration()['preview'] : [];
            $rawFrames = is_array($preview['images']['frames'] ?? null) ? $preview['images']['frames'] : [];
            $previewKeys = [];
            foreach (array_values($rawFrames) as $i => $frameName) {
                if (is_string($frameName) && $frameName !== '') {
                    $previewKeys[] = ['scene' => $i + 1, 'key' => $asset->prefix() . 'hls/' . $frameName];
                }
            }
            $qaRaw = is_array($preview['qa'] ?? null) ? $preview['qa'] : null;
            $qaSummary = null;
            if ($qaRaw !== null) {
                $rawIssues = is_array($qaRaw['issues'] ?? null) ? $qaRaw['issues'] : [];
                $qaSummary = [
                    'passed' => (bool) ($qaRaw['passed'] ?? false),
                    'error_count' => (int) ($qaRaw['error_count'] ?? 0),
                    'warning_count' => (int) ($qaRaw['warning_count'] ?? 0),
                    'issues' => array_slice(array_values(array_map(static function (mixed $item): array {
                        if (!is_array($item)) {
                            return ['message' => (string) $item];
                        }
                        return array_filter([
                            'severity' => $item['severity'] ?? null,
                            'code' => $item['code'] ?? null,
                            'scene' => $item['scene'] ?? null,
                            'message' => $item['message'] ?? null,
                        ], static fn(mixed $v): bool => $v !== null);
                    }, $rawIssues)), 0, 25),
                ];
            }
            $errCount = (int) ($qaSummary['error_count'] ?? 0);
            $warnCount = (int) ($qaSummary['warning_count'] ?? 0);

            return [
                'drafted' => true,
                'modular' => true,
                'title' => $title,
                'scenes' => count($scenes),
                'fps' => $fps,
                'duration_seconds' => round($cursorMs / 1000, 1),
                'preview_ready' => true,
                'qa' => $qaSummary,
                'preview_keys' => $previewKeys,
                'next' => $errCount > 0
                    ? "CONTRÔLE QUALITÉ — {$errCount} défaut(s) détecté(s) (voir qa.issues) et tu vois chaque scène ci-dessous. Corrige UNIQUEMENT la ou les scènes fautives avec `draft_2d_scene(scene_number: N, ..., finalize: true)` avant de proposer `render_2d_video`."
                    : "Toutes les scènes assemblées ({$fps} ips + SFX studio) sont visibles ci-dessous (audit automatique : 0 erreur, {$warnCount} avertissement(s)). Inspecte VISUELLEMENT chaque scène comme un directeur artistique exigeant : si une seule scène peut être améliorée, corrige uniquement cette scène avec `draft_2d_scene(scene_number: N, ..., finalize: true)` ; si toutes les scènes sont impeccables, propose maintenant `render_2d_video`.",
            ];
        }

        return [
            'drafted' => true,
            'modular' => true,
            'title' => $title,
            'scenes' => count($scenes),
            'fps' => $fps,
            'duration_seconds' => round($cursorMs / 1000, 1),
            'next' => "Les aperçus de toutes les scènes se préparent. Propose maintenant `render_2d_video`.",
        ];
    }
}
