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
                'html' => ['type' => 'string', 'description' => 'Le document HTML complet HyperFrames (1920x1080, data-composition-id="main", data-start="0", data-duration="N", data-width="1920", data-height="1080", aucune URL externe). '
                    . 'DIRECTION ARTISTIQUE & RÉALISATION NIVEAU AGENCE / TV / APPLE / KURZGESAGT (INTERDICTION ABSOLUE DES SLIDES POWERPOINT / CANVA RÉPÉTITIVES) : '
                    . '1) **VARIÉTÉ DE PLANS CINÉMATOGRAPHIQUES OBLIGATOIRE** : INTERDICTION de répéter la même mise en page (ex. "titre à gauche + petite carte à droite sur le même fond") sur 2 scènes consécutives ! Chaque scène DOIT changer radicalement de cadrage, d\'échelle et d\'énergie : '
                    . '   - **Plan cinétique plein cadre** : typographie géante (110–175 px) centrée ou décalée qui claque et remplit l\'écran avec rythme, zéro petite boîte sage. '
                    . '   - **Gros plan héros (75–90 % de l\'écran) + vrai mouvement de caméra** : une interface réaliste, un schéma ou un visuel occupe presque tout l\'écran, et la caméra zoome/panote dessus (`transform: scale(1.0 → 1.28) translate(...)`) pour suivre exactement le détail commenté par la voix (style Apple / Stripe / démo produit). '
                    . '   - **Rupture visuelle / changement de polarité** : change de fond plein écran entre les temps forts (ex. bascule sur fond sombre dramatique ou couleur vive d\'accent au moment de tension ou de révélation, puis retour lumineux à la résolution) avec des **transitions dynamiques** (`clip-path: circle(...)` / wipe / glissement caméra continu, pas un simple fondu identique partout). '
                    . '2) **VISUELS VECTORIELS SVG (`assets/*.svg`) EN TAILLE HÉROS ET ANIMÉS** : n\'enferme JAMAIS un visuel SVG dans un petit rond blanc ou une carte timbre-poste de 150 px ! Donne-lui une présence généreuse (420–780 px) intégrée directement dans la scène. Tu peux écrire `<div data-inline-svg="assets/nom.svg"></div>` pour que le moteur injecte le vrai `<svg>` dans le DOM : tu peux alors animer ses `<path>` et `<g>` internes avec Anime.js (`strokeDashoffset`, apparitions échelonnées, pulsation, rebond — style Kurzgesagt / Duolingo !). '
                    . '3) **3D WebGL (`vendor/three.min.js`)** disponible si le sujet s\'y prête (`WebGLRenderer` avec `antialias:true, alpha:true, preserveDrawingBuffer:true`, piloté déterministiquement dans `seek(sec)`). '
                    . '4) **FINITION ZÉRO DÉFAUT** : chiffres/pourcentages en `white-space: nowrap; font-variant-numeric: tabular-nums;`, zéro texte coupé ou qui chevauche un autre texte, bande basse de 130 px dégagée pour les sous-titres. Utilitaires optionnels dans `vendor/studio-kit.css`. '
                    . '5) **SYNCHRONISATION AUDIO-FIRST (ZÉRO FREEZE)** : le serveur injecte `window.__AUDIO_TIMING = { total_ms, scenes: [{ step, start, duration }] }` (en ms). Cale chaque scène `i` sur `window.__AUDIO_TIMING.scenes[i]`, échelonne les entrées sur `0% → 75%` de `s.duration`, maintiens un MOUVEMENT CONTINU de caméra/éléments sur `0% → 100%`. '
                    . '6) **Librairies locales** : `vendor/anime.min.js` (Anime.js v3 : `window.__timelines["main"] = { seek: function(sec){ ... }, time: ... }`), `vendor/three.min.js`, `vendor/lucide.min.js`, `vendor/open-peeps.js`, `vendor/studio-kit.css`, `logo.png`, `assets/*.svg`, `assets/*.png`.'],
                'scenes' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => self::MAX_SCENES,
                    'description' => 'Les scènes de la vidéo, dans l\'ordre, avec leur titre, leur durée et le texte dit par la voix off.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string', 'description' => 'Titre court de la scène (pour les chapitres).'],
                            'duration_seconds' => ['type' => 'number', 'minimum' => 1, 'maximum' => 120, 'description' => 'Durée de la scène en secondes.'],
                            'voice_text' => ['type' => 'string', 'description' => 'Texte lu par la voix off pendant cette scène, écrit comme un vrai formateur humain qui parle à un collègue : français parlé chaleureux, naturel, fluide, avec des transitions orales vivantes (« Alors, imaginez… », « Le premier réflexe, c\'est tout simple… »). Jamais de style robotique, ni de listes sèches (« Un : … Deux : … »), ni de slogans IA. Vide si silencieux.'],
                        ],
                        'required' => ['title', 'duration_seconds'],
                    ],
                ],
                'fps' => ['type' => 'integer', 'minimum' => 15, 'maximum' => 60, 'description' => 'Images par seconde (30 par défaut).'],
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
            if ($sTitle === '' || !(is_int($dur) || is_float($dur)) || $dur < 1 || $dur > 120) {
                throw new RuntimeException('Chaque scène a un titre et une durée entre 1 et 120 secondes.');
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

        $narration['edits'] = $edits;
        $narration['composition'] = [
            'html' => $html,
            'fps' => $fps,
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
        if (!str_contains($html, 'data-composition-id') || !str_contains($html, 'data-duration')) {
            throw new RuntimeException('La composition HyperFrames doit déclarer data-composition-id et data-duration.');
        }
        $lower = strtolower($html);
        foreach (['src="http://', "src='http://", 'src="https://', "src='https://", 'src="//', "src='//", 'href="http://', "href='http://", 'href="https://', "href='https://", 'url(http://', 'url(https://', 'url("http://', 'url("https://', "url('http://", "url('https://"] as $pattern) {
            if (str_contains($lower, $pattern)) {
                throw new RuntimeException("Aucune ressource externe n'est autorisée ({$pattern}) : utilise vendor/anime.min.js, vendor/lucide.min.js, vendor/open-peeps.js et logo.png.");
            }
        }
    }
}
