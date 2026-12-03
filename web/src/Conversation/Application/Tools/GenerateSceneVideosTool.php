<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaPlayback;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Agent\Infrastructure\MediaStore;
use Agent\Infrastructure\SceneVideoGenerator;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Generates high-craft AI video clips (MP4 via OpenRouter's advanced video models like Google Veo 3.1
 * or ByteDance Seedance 2.5) and stores them privately in MinIO under `assets/<name>.mp4` so
 * `make_film` can embed them either full-bleed behind crisp animated typography/HUD overlays
 * or framed inside a sleek rounded PiP / split-screen card.
 */
final class GenerateSceneVideosTool extends TrainingTool
{
    public const MAX_CLIPS = 3;
    private const SAFE_NAME = '/\A[a-z0-9][a-z0-9_-]{0,40}\.mp4\z/';

    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private MediaPlayback $playback,
        private MediaStore $store,
        private SceneVideoGenerator $generator,
        private EntityManagerInterface $em,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'generate_scene_videos';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Génère jusqu'à 3 plans vidéo cinéma générés par IA (1080p MP4, lancés en parallèle) et les enregistre localement sous `assets/<nom>.mp4` pour les incruster ensuite dans tes scènes `make_film` (soit en arrière-plan cinéma plein écran sous une typographie cinétique / des cartes animées, soit dans un cadre arrondi / écran partagé). "
                . "UTILISE CET OUTIL en tant que Directeur Artistique dès que la présence humaine, un décor réel, une gestuelle métier ou une ambiance cinéma renforcent l'objectif du créateur (onboarding, sécurité terrain/atelier, relation client, management, santé, RSE, film de marque ou mix vidéo réaliste + motion design), même si le créateur n'a pas mentionné explicitement « vidéo IA ». "
                . "CONSEILS DE QUALITÉ CINÉMA : écris le `prompt` en ANGLAIS descriptif de chef opérateur (sujet précis, éclairage, mouvement de caméra lent et fluide, profondeur de champ, palette chromatique harmonisée avec les scènes 2D, ZÉRO texte à l'écran). Privilégie 1 à 3 plans forts (ouverture cinéma, plan métier au milieu, conclusion) plutôt que de surcharger chaque scène. "
                . "RÈGLES DU PLAN (une image de formation montre un geste, pas une ambiance) : 1) le geste métier précis, nommé par ce que font les mains et sur quoi (« gloved hand pressed flat on the front tyre », jamais « inspecting the forklift ») ; 2) les visages utiles visibles : la personne qui apprend ou écoute est vue de face ou de trois quarts, jamais de dos ; 3) le lieu ancré dans deux ou trois détails réels du pays et du métier (mobilier, lumière, tenue), pas un décor de banque d'images ; 4) aucun mot creux (« cinematic », « stunning », « epic », « beautiful lighting », « professional ») : remplace chacun par un fait visible. N'ajoute jamais d'usure, de saleté ni de désordre qui contredirait le message de la formation (hygiène, sécurité, qualité). Pour un plan vidéo : une seule action qui commence et finit dans le plan, et un seul mouvement de caméra, motivé par ce geste. "
                . "Ne mentionne jamais les noms techniques des modèles ni des fournisseurs au créateur.",
            'input_schema' => $this->schema([
                'title' => ['type' => 'string', 'description' => 'Titre court du film en préparation (si pas encore créé).'],
                'clips' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => self::MAX_CLIPS,
                    'description' => 'Liste de 1 à 3 plans vidéo IA à générer en parallèle.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => ['type' => 'string', 'description' => 'Nom de fichier sûr en minuscules finissant par .mp4, ex. "intro_bureau.mp4" ou "atelier_securite.mp4".'],
                            'prompt' => ['type' => 'string', 'description' => 'Prompt cinématographique en anglais précis : sujet, action concrète, éclairage, mouvement de caméra (slow dolly-in, gentle pan, shallow depth of field), ambiance visuelle, zéro texte.'],
                            'duration' => ['type' => 'integer', 'minimum' => 4, 'maximum' => 10, 'description' => 'Durée du plan en secondes (6 par défaut ; 4, 6 ou 8 recommandé — si la voix off dure plus longtemps, la plateforme l\'adapte automatiquement sans gel d\'image).'],
                            'aspect' => ['type' => 'string', 'enum' => ['16:9', '1:1', '4:3', '9:16'], 'description' => 'Format du plan : 16:9 (défaut, plein écran ou carte large), 4:3 ou 1:1 (encart carré/split-screen), 9:16 (mockup smartphone).'],
                            'quality' => ['type' => 'string', 'enum' => ['cinema', 'fast'], 'description' => 'cinema (défaut : qualité maximale 1080p) ou fast (génération plus rapide).'],
                        ],
                        'required' => ['name', 'prompt'],
                    ],
                ],
            ], ['clips']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        if (!$this->generator->isConfigured()) {
            throw new RuntimeException("La génération de vidéos IA n'est pas configurée sur cette plateforme (clé API manquante dans l'administration).");
        }
        $rawClips = is_array($input['clips'] ?? null) ? $input['clips'] : [];
        if ($rawClips === [] || count($rawClips) > self::MAX_CLIPS) {
            throw new RuntimeException('Indique entre 1 et ' . self::MAX_CLIPS . ' plans vidéo à générer.');
        }

        $title = is_string($input['title'] ?? null) && trim($input['title']) !== ''
            ? mb_substr(trim($input['title']), 0, Draft2dVideoTool::TITLE_MAX)
            : 'Film animé';
        $request = $conversation->getTrainingRequest();
        if ($request === null || $request->getSoftware() !== TrainingSoftware::ANIMATION_2D) {
            $request = new TrainingRequestEntity($conversation->getWorkspace(), $user, $title, TrainingSoftware::ANIMATION_2D);
            $request->entitle($title);
            $request->markServerRendered();
            $this->em->persist($request);
            $conversation->attach($request);
        }
        $asset = $this->playback->ofRequest($request);
        if ($asset === null) {
            $asset = MediaAssetEntity::for2d($request, 10000, [['step' => 1, 'start_ms' => 0, 'end_ms' => 10000]]);
            $this->em->persist($asset);
        }
        $this->em->flush();

        $narration = $asset->getNarration() ?? [];
        $storedAssets = is_array($narration['assets'] ?? null) ? $narration['assets'] : [];
        $assetUrlBase = sprintf('/api/workspaces/%s/media/%s/assets/', $conversation->getWorkspace()->getId(), $asset->getId());

        $generated = [];
        $toRun = [];
        $toRunMeta = [];

        foreach ($rawClips as $item) {
            if (!is_array($item)) {
                throw new RuntimeException('Chaque plan vidéo doit indiquer un nom et une description.');
            }
            $name = is_string($item['name'] ?? null) ? strtolower(trim($item['name'])) : '';
            if (preg_match(self::SAFE_NAME, $name) !== 1) {
                throw new RuntimeException("Nom de fichier vidéo invalide ({$name}) : utilise uniquement minuscules, chiffres, tirets et `.mp4`.");
            }
            $prompt = is_string($item['prompt'] ?? null) ? trim($item['prompt']) : '';
            if ($prompt === '') {
                throw new RuntimeException("Le plan vidéo {$name} doit avoir une description.");
            }
            $duration = isset($item['duration']) && (is_int($item['duration']) || is_float($item['duration']))
                ? max(4, min(10, (int) round($item['duration'])))
                : 6;
            $aspect = is_string($item['aspect'] ?? null) && in_array($item['aspect'], ['16:9', '1:1', '4:3', '9:16'], true)
                ? $item['aspect']
                : '16:9';
            $quality = is_string($item['quality'] ?? null) && in_array($item['quality'], ['cinema', 'fast'], true)
                ? $item['quality']
                : 'cinema';
            $configuredModel = $this->generator->configuredModel($quality);
            $hash = hash('sha256', json_encode(['video', $prompt, $duration, $aspect, $quality, $configuredModel], JSON_THROW_ON_ERROR));

            $existing = $storedAssets[$name] ?? null;
            if (is_array($existing) && ($existing['hash'] ?? '') === $hash && is_string($existing['key'] ?? null) && $this->store->size($existing['key']) !== null) {
                $generated[] = [
                    'name' => $name,
                    'path' => "assets/{$name}",
                    'url' => $assetUrlBase . $name,
                    'duration' => (int) ($existing['duration'] ?? $duration),
                    'aspect' => $aspect,
                    'cached' => true,
                ];
                continue;
            }

            $toRun[] = [
                'prompt' => $prompt,
                'duration' => $duration,
                'aspect' => $aspect,
                'resolution' => '1080p',
                'quality' => $quality,
            ];
            $toRunMeta[] = [
                'name' => $name,
                'hash' => $hash,
                'aspect' => $aspect,
            ];
        }

        if ($toRun !== []) {
            $results = $this->generator->generateBatch($toRun);
            foreach ($results as $idx => $result) {
                $meta = $toRunMeta[$idx];
                $name = $meta['name'];
                $s3Key = $asset->prefix() . 'assets/' . $name;
                $this->store->put($s3Key, $result['bytes'], $result['mime']);
                $storedAssets[$name] = [
                    'key' => $s3Key,
                    'hash' => $meta['hash'],
                    'kind' => 'video',
                    'aspect' => $meta['aspect'],
                    'duration' => $result['duration'],
                    'provider' => $result['provider'],
                    'model' => $result['model'],
                    'cost_usd' => $result['cost_usd'],
                ];
                $generated[] = [
                    'name' => $name,
                    'path' => "assets/{$name}",
                    'url' => $assetUrlBase . $name,
                    'duration' => $result['duration'],
                    'aspect' => $meta['aspect'],
                    'cached' => false,
                ];
            }
        }

        $narration['assets'] = $storedAssets;
        $asset->narrate($narration);
        $this->em->flush();

        $availableVideos = [];
        foreach ($storedAssets as $k => $v) {
            if (is_string($k) && str_ends_with($k, '.mp4')) {
                $availableVideos[] = "assets/{$k}";
            }
        }

        return [
            'generated' => $generated,
            'available_videos' => $availableVideos,
            'next' => "Ces médias sont réunis pour le film : l'atelier les recevra tous avec `make_film` et les montrera tels quels. Dis dans son `brief` où chacun doit servir, en le nommant par son fichier.",
        ];
    }
}
