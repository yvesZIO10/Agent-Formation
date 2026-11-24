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
            'description' => 'Prépare (ou ajuste) une leçon vidéo 2D animée de qualité studio rendue côté serveur, sans filmer un poste. '
                . 'Utilise cet outil automatiquement dès que le créateur demande une vidéo explicative, pédagogique ou animée en langage naturel, même s\'il ne mentionne aucun élément graphique. '
                . 'Enrichis chaque scène par défaut avec des animations fluides (vendor/anime.min.js, jamais GSAP), des icônes pertinentes (vendor/lucide.min.js), '
                . 'un personnage présentateur si pertinent (vendor/open-peeps.js) et le logo (logo.png) — aucune URL http(s) externe, 1920x1080, data-composition-id="main", data-duration. '
                . 'Ne mentionne jamais les noms techniques (HyperFrames, Anime.js, Lucide, Open Peeps) au créateur. '
                . 'Cet outil génère d\'abord 3 images d\'aperçu en quelques secondes ; propose ensuite render_2d_video pour que le clic du créateur lance le rendu complet.',
            'input_schema' => $this->schema([
                'title' => ['type' => 'string', 'description' => 'Le titre de la leçon 2D, ' . self::TITLE_MAX . ' caractères au plus.'],
                'html' => ['type' => 'string', 'description' => 'Le document HTML complet HyperFrames (1920x1080, data-composition-id="main", data-start="0", data-duration="N", data-width="1920", data-height="1080", aucune URL externe). '
                    . 'NIVEAU AGENCE MOTION DESIGN (INTERDICTION ABSOLUE DES SLIDES POWERPOINT BASIQUES) : '
                    . '1) **3D Isométrique / WebGL** disponible via `vendor/three.min.js` (`window.THREE`, WebGLRenderer avec antialias:true, preserveDrawingBuffer:true, caméra orthographique isométrique, objets 3D extrudés/stylisés, lumières directionnelles + ombres portées, pilotés déterministiquement dans `seek(sec)` puis `renderer.render(scene, camera)`). Utilise la 3D isométrique dès que le sujet s\'y prête (atelier, flux, bureau, logistique, sécurité, process métier) ! '
                    . '2) **Style Éditorial SaaS haut de gamme** : fond crème à grille papier millimétré subtile (`#FAF8F4` + `linear-gradient` 48px) OU fond sombre profond avec halos lumineux ; **typographie éditoriale mixte** obligatoire (`Inter` 800 gras + `EB Garamond` italique sur les mots clés d\'emphase) ; cartes UI tactiles avec ombres ambiantes multicouches, notifications qui s\'empilent, curseur animé qui clique, toggles qui basculent, compteurs animés, mockups d\'écran avec zooms cinétiques calés sur les mots parlés. '
                    . '3) **SYNCHRONISATION AUDIO-FIRST (ZÉRO FREEZE)** : le serveur injecte `window.__AUDIO_TIMING = { total_ms, scenes: [{ step, start, duration }] }` (en ms) avec la durée EXACTE de chaque voix off. Cale TOUJOURS chaque scène `i` sur `var s = (window.__AUDIO_TIMING && window.__AUDIO_TIMING.scenes[i]) || { start: ..., duration: ... };`, échelonne les apparitions et zooms sur `0% → 80%` de `s.duration`, maintiens un MOUVEMENT CONTINU sur `0% → 100%` (caméra/3D/drift/particules), et fais des transitions fluides (450 ms) entre scènes. '
                    . '4) **Librairies locales** : `vendor/anime.min.js` (Anime.js v3 : `var tl = anime.timeline({ autoplay: false });` + `window.__timelines["main"] = { seek: function(sec){ tl.seek(sec * 1000); /* + render Three.js si présent */ }, time: ... }`), `vendor/three.min.js` (`THREE`), `vendor/lucide.min.js` (`lucide.createIcons()`), `vendor/open-peeps.js` (`OpenPeeps.render(...)`), `logo.png`.'],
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

        return [
            'drafted' => true,
            'title' => $title,
            'scenes' => count($scenes),
            'duration_seconds' => round($cursorMs / 1000, 1),
            'next' => "Les 3 images d'aperçu de la leçon 2D se préparent en quelques secondes. Propose maintenant render_2d_video : sa carte affichera ces aperçus et le clic du créateur lancera le rendu complet.",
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
