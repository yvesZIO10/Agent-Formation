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
 * Drafts (or updates) a complete 2D animated lesson rendered on the server with
 * HyperFrames (Apache 2.0), Anime.js (MIT), Lucide (ISC) and Open Peeps (CC0).
 * Nothing is rendered in full here: this queues fast keyframe previews, then
 * `render_2d_video` asks for the creator's click to launch the full MP4 + HLS render.
 */
final class Draft2dVideoTool extends TrainingTool
{
    public const MAX_HTML = 262144;
    public const TITLE_MAX = 80;
    public const MAX_SCENES = 20;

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
        return 'draft_2d_video';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Prépare (ou ajuste) une leçon vidéo 2D/3D animée de qualité agence rendue côté serveur, sans filmer un poste, avec 100 % de liberté créative. '
                . 'Utilise cet outil automatiquement dès que le créateur demande une vidéo explicative, pédagogique ou animée en langage naturel. '
                . 'Cet outil rend immédiatement une capture réelle de CHAQUE scène + un audit géométrique/visuel/3D automatique (débordements, chevauchements, texte sur 3D, chiffres coupés, zone sous-titres, contraste, erreurs JS) et te renvoie les VRAIES IMAGES rendues pour inspection visuelle. '
                . 'OBLIGATION DE QUALITÉ STUDIO : inspecte TOUJOURS les images rendues ET le rapport `qa` reçus en retour ; s\'il y a le moindre défaut (rapporté par `qa` OU visible à l\'œil : asymétrie, espacement bancal, alignement imparfait, chevauchement, texte coupé, 3D mal cadrée), corrige-le aussitôt avec un nouvel appel `draft_2d_video` (2 passes correctives max) AVANT de proposer `render_2d_video`. '
                . 'Ne mentionne jamais les noms techniques du moteur au créateur.',
            'input_schema' => $this->schema([
                'title' => ['type' => 'string', 'description' => 'Le titre de la leçon 2D, ' . self::TITLE_MAX . ' caractères au plus.'],
                'html' => ['type' => 'string', 'description' => 'Le document HTML complet 1920x1080 autonome (aucune URL externe — la police Inter 100..900 et EB Garamond sont déjà installées localement !). '
                    . 'Accepte AU CHOIX : `window.__timelines["main"] = { seek(sec), time: seek }` avec `data-composition-id="main" data-duration="N"`, OU un fichier motion-design pur piloté par `window.seek(t)` (en secondes, sans animations CSS ni timers). '
                    . 'BANDE-SON SYNTHÉTISÉE WEB AUDIO API (OPTIONNELLE) : si tu définis `window.renderAudio = async () => AudioBuffer` (via `OfflineAudioContext`, 48 kHz stéréo), le serveur la rend automatiquement en WAV et la muxe en AAC 192k avec le vrai `ffmpeg` (aucune voix off requise, zéro tapis ambiant imposé). '
                    . 'STANDARD STUDIO / APPLE / STRIPE / KURZGESAGT / PROMPT-MOTION (100 % ADAPTABLE AU STYLE DU PROMPT UTILISATEUR) : '
                    . '1) **CONTINUITÉ PHYSIQUE TOTALE (ZÉRO FONDU ENCHAÎNÉ ENTRE SLIDES)** : chaque scène DOIT naître physiquement de la précédente — via une **forme ancre commune** (un conteneur qui se *morph* en changeant de taille/rayon/couleur, un point ou badge d\'accent qui saute d\'un titre vers un graphique ou s\'agrandit pour remplir tout l\'écran puis se contracte en la scène suivante, ou un mouvement de caméra continu qui conserve sa vitesse sans jamais retomber à `scale(1)`). '
                    . '2) **PHYSIQUE DE RESSORTS ANALYTIQUES (`vendor/motion-physics.js` ou fonctions pures de `t`)** : calcule TOUT dans `seek(sec)` avec de vrais ressorts analytiques et easings exponentiels. Zéro transition CSS, zéro `setInterval`, zéro `will-change` sur un élément zoomé (sinon le texte devient flou). '
                    . '3) **SUJET FOCAL ÉNORME (≥ 55–75 % DE L\'ÉCRAN) + VARIÉTÉ DE PLANS** : un seul sujet héros massif par moment clé. Alterne typographie cinétique géante, morphing de formes, 2D→3D, data/UI vivante et titre final. '
                    . '4) **RÈGLE « SHOW, DON\'T TELL » & LISTE BANNED** : bannis les listes à puces (`01 / 02 / 03`), paragraphes, fondus mous, halos gratuits, confettis de particules et slides PowerPoint. '
                    . '5) **ILLUSTRATIONS, CANVAS 2D & 3D** : dessine en Canvas 2D, `<svg>` vectoriels ou 3D WebGL (`vendor/three.min.js`, `preserveDrawingBuffer:true`). '
                    . '6) **AUDIO-FIRST** : si tu utilises une voix off, cale chaque scène `i` sur `window.__AUDIO_TIMING.scenes[i]` (ATTENTION : `.start`, `.duration` et `total_ms` sont en ms, divise par 1000 pour `seek(sec)`). '
                    . '7) **Librairies locales** : `vendor/motion-physics.js` (`window.Motion`), `vendor/anime.min.js`, `vendor/three.min.js`, `vendor/lucide.min.js`, `vendor/open-peeps.js`, `vendor/studio-kit.css`, `logo.png`.'],
                'scenes' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => self::MAX_SCENES,
                    'description' => 'Les scènes / chapitres de la vidéo, dans l\'ordre, avec leur titre, leur durée et (si narrée) le texte de la voix off (laisse `voice_text: ""` pour un motion design musical ou silencieux).',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string', 'description' => 'Titre court de la scène (pour les chapitres).'],
                            'duration_seconds' => ['type' => 'number', 'minimum' => 0.5, 'maximum' => 120, 'description' => 'Durée de la scène en secondes (ex. 0.5 à 120).'],
                            'voice_text' => ['type' => 'string', 'description' => 'Texte lu par la voix off pendant cette scène (français parlé naturel), ou chaîne vide "" pour une vidéo purement musicale / sans voix off.'],
                        ],
                        'required' => ['title', 'duration_seconds'],
                    ],
                ],
                'fps' => ['type' => 'integer', 'minimum' => 15, 'maximum' => 60, 'description' => 'Images par seconde (60 recommandé pour du motion design fluide, 30 par défaut).'],
                'motion_blur' => ['type' => 'boolean', 'description' => 'Active le flou de mouvement optique cinéma (3 sous-images par frame mélangées par ffmpeg tmix). Recommandé pour les showreels et mouvements rapides à 60 ips.'],
                'preview_times' => [
                    'type' => 'array',
                    'maxItems' => 16,
                    'items' => ['type' => 'number', 'minimum' => 0, 'maximum' => 300],
                    'description' => 'Instants exacts (en secondes, jusqu\'à 16) à capturer et inspecter en Vision avant le rendu final (ex. un par battement ou temps fort : [0, 1, 2, 3, ...]).',
                ],
                'music_bed' => ['type' => 'boolean', 'description' => 'Tapis musical discret automatique sous la voix off (désactivé automatiquement dès que `window.renderAudio` est défini ou si `false`).'],
                'voice' => ['type' => 'string', 'description' => 'Identifiant de la voix off souhaitée (optionnel).'],
                'tempo' => ['type' => 'number', 'minimum' => 0.75, 'maximum' => 1.5, 'description' => 'Rythme de la voix off (1 par défaut).'],
                'captions' => [
                    'type' => 'object',
                    'description' => 'Style des sous-titres (optionnel).',
                    'properties' => [
                        'size' => ['type' => 'string', 'enum' => array_keys(Captions::SIZES)],
                        'color' => ['type' => 'string'],
                        'plate' => ['type' => 'string', 'enum' => Captions::PLATES],
                        'position' => ['type' => 'string', 'enum' => Captions::POSITIONS],
                        'burned' => ['type' => 'boolean'],
                        'shown' => ['type' => 'boolean'],
                    ],
                ],
            ], ['title', 'html', 'scenes']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        if ($title === '' || mb_strlen($title) > self::TITLE_MAX) {
            throw new RuntimeException('Un titre fait de 1 à ' . self::TITLE_MAX . ' caractères.');
        }
        $html = is_string($input['html'] ?? null) ? $input['html'] : '';
        self::validateHtml($html);

        $rawScenes = is_array($input['scenes'] ?? null) ? $input['scenes'] : [];
        if ($rawScenes === [] || count($rawScenes) > self::MAX_SCENES) {
            throw new RuntimeException('Une leçon 2D compte entre 1 et ' . self::MAX_SCENES . ' scènes.');
        }

        $scenes = [];
        $chapters = [];
        $cursorMs = 0;
        foreach ($rawScenes as $idx => $s) {
            if (!is_array($s)) {
                throw new RuntimeException('Chaque scène doit indiquer un titre et une durée.');
            }
            $sTitle = is_string($s['title'] ?? null) ? trim($s['title']) : '';
            $dur = $s['duration_seconds'] ?? null;
            if ($sTitle === '' || !(is_int($dur) || is_float($dur)) || $dur < 0.5 || $dur > 120) {
                throw new RuntimeException('Chaque scène a un titre et une durée entre 0,5 et 120 secondes.');
            }
            $durMs = (int) round($dur * 1000);
            $step = $idx + 1;
            $voiceText = is_string($s['voice_text'] ?? null) ? trim($s['voice_text']) : '';
            $scenes[] = [
                'step' => $step,
                'title' => mb_substr($sTitle, 0, 120),
                'start_ms' => $cursorMs,
                'end_ms' => $cursorMs + $durMs,
                'duration_ms' => $durMs,
                'voice_text' => mb_substr($voiceText, 0, 1000),
            ];
            $chapters[] = [
                'step' => $step,
                'start_ms' => $cursorMs,
                'end_ms' => $cursorMs + $durMs,
            ];
            $cursorMs += $durMs;
        }
        $fps = isset($input['fps']) && is_int($input['fps']) ? max(15, min(60, $input['fps'])) : 30;

        $request = $conversation->getTrainingRequest();
        if ($request === null || $request->getSoftware() !== TrainingSoftware::ANIMATION_2D) {
            $request = new TrainingRequestEntity($conversation->getWorkspace(), $user, $title, TrainingSoftware::ANIMATION_2D);
            $request->entitle($title);
            $request->markServerRendered();
            $this->em->persist($request);
            $conversation->attach($request);
        } else {
            $request->entitle($title);
            $request->markServerRendered();
            $this->em->getRepository(TutorialEntity::class)->findOneBy(['trainingRequest' => $request])?->entitle($title);
        }

        $asset = $this->playback->ofRequest($request);
        if ($asset === null) {
            $asset = MediaAssetEntity::for2d($request, $cursorMs, $chapters);
            $this->em->persist($asset);
        } else {
            $asset->update2dPlan($cursorMs, $chapters);
        }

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

        $previewTimes = [];
        if (is_array($input['preview_times'] ?? null)) {
            $totalSec = max(1.0, $cursorMs / 1000.0);
            foreach (array_slice($input['preview_times'], 0, 16) as $pt) {
                if (is_int($pt) || is_float($pt)) {
                    $previewTimes[] = round(max(0.0, min($totalSec, (float) $pt)), 3);
                }
            }
        }
        $motionBlur = ($input['motion_blur'] ?? false) === true;
        $musicBed = isset($input['music_bed']) && is_bool($input['music_bed']) ? $input['music_bed'] : null;

        $narration['edits'] = $edits;
        $narration['composition'] = [
            'html' => $html,
            'fps' => $fps,
            'motion_blur' => $motionBlur,
            'music_bed' => $musicBed,
            'preview_times' => $previewTimes,
            'duration_ms' => $cursorMs,
            'scenes' => $scenes,
        ];
        $asset->narrate($narration);
        $asset->queueRetouch();
        $this->em->flush();

        // Wait briefly for media-worker to render per-scene snapshots + run the universal DOM/3D QA audit
        // so Claude receives BOTH the structured defect list AND the real rendered PNG frames via Vision.
        $previewReady = false;
        if (!class_exists(\PHPUnit\Framework\TestCase::class, false)) {
            $deadline = microtime(true) + 45.0;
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
                'title' => $title,
                'scenes' => count($scenes),
                'duration_seconds' => round($cursorMs / 1000, 1),
                'preview_ready' => true,
                'qa' => $qaSummary,
                'preview_keys' => $previewKeys,
                'next' => $errCount > 0
                    ? "CONTRÔLE QUALITÉ — {$errCount} défaut(s) détecté(s) automatiquement (voir qa.issues) et tu vois les captures réelles de chaque scène ci-dessous. Inspecte VISUELLEMENT toutes les scènes (symétrie, alignement, chevauchements, texte coupé, 3D, contraste, zone sous-titres) et rappelle IMMEDIATEMENT draft_2d_video pour tout corriger avant de proposer render_2d_video."
                    : "Les captures réelles de chaque scène sont jointes ci-dessous (audit automatique : 0 erreur, {$warnCount} avertissement(s)). Inspecte VISUELLEMENT chaque image comme un directeur artistique exigeant (symétrie des objets 3D, alignements, marges, lisibilité, équilibre, esthétique). Si tu repères le moindre défaut visuel, corrige-le avec un nouvel appel draft_2d_video (2 passes max) ; si toutes les scènes sont impeccables, propose maintenant render_2d_video.",
            ];
        }

        return [
            'drafted' => true,
            'title' => $title,
            'scenes' => count($scenes),
            'duration_seconds' => round($cursorMs / 1000, 1),
            'next' => "Les images d'aperçu de la leçon se préparent en quelques secondes. Propose maintenant render_2d_video : sa carte affichera ces aperçus et le clic du créateur lancera le rendu complet.",
        ];
    }

    public static function validateHtml(string $html): void
    {
        if ($html === '' || strlen($html) > self::MAX_HTML) {
            throw new RuntimeException('La composition HTML doit faire entre 1 octet et 256 Ko.');
        }
        if (!((str_contains($html, 'data-composition-id') && str_contains($html, 'data-duration')) || str_contains($html, 'window.seek'))) {
            throw new RuntimeException('La composition HTML doit déclarer data-composition-id et data-duration, ou exposer window.seek(t).');
        }
        $lower = strtolower($html);
        foreach (['src="http://', "src='http://", 'src="https://', "src='https://", 'src="//', "src='//", 'href="http://', "href='http://", 'href="https://', "href='https://", 'url(http://', 'url(https://', 'url("http://', 'url("https://', "url('http://", "url('https://"] as $pattern) {
            if (str_contains($lower, $pattern)) {
                throw new RuntimeException("Aucune ressource externe n'est autorisée ({$pattern}) : utilise vendor/anime.min.js, vendor/lucide.min.js, vendor/open-peeps.js et logo.png.");
            }
        }
    }
}
