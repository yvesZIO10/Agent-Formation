<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaPlayback;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Agent\Infrastructure\MediaStore;
use Agent\Infrastructure\SceneVisualGenerator;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Generates high-craft raster AI images (studio photography, editorial artwork, 3D visuals,
 * realistic scenes) via OpenRouter's top image models and stores them privately in MinIO under
 * `assets/<name>.png` (or `.jpg`/`.webp`) so `make_film` can embed and animate them cleanly
 * (Ken Burns motion, framed split-screen cards, parallax layers, crisp typography overlays).
 */
final class GenerateSceneImagesTool extends TrainingTool
{
    public const MAX_IMAGES = 4;
    private const SAFE_NAME = '/\A[a-z0-9][a-z0-9_-]{0,40}\.(png|jpg|jpeg|webp)\z/';

    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private MediaPlayback $playback,
        private MediaStore $store,
        private SceneVisualGenerator $generator,
        private EntityManagerInterface $em,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'generate_scene_images';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Génère jusqu'à 4 images haute qualité sur mesure (photographie studio, illustration éditoriale, décor 3D réaliste, visuel produit ou scène métier) et les enregistre localement sous `assets/<nom>.png` (ou `.jpg`) pour les intégrer et animer dans `make_film` (parallaxe 2.5D, léger zoom Ken Burns dans une carte arrondie ou écran partagé, ou fond stylisé sous un voile sombre + typographie cinétique). "
                . "UTILISE CET OUTIL en Directeur Artistique dès qu'un visuel photographique, un portrait métier, un décor ou une illustration éditoriale enrichit l'objectif du créateur (même s'il n'a pas explicitement demandé une image), sans jamais tomber dans le diaporama de photos fixes. "
                . "RÈGLE ANTI-DIAPORAMA : n'enchaîne jamais 5 photos fixes plein écran à la suite ; combine tes images IA avec de vraies animations 2D/3D fluides, des cartes UI interactives, des compteurs et des transitions cinéma. "
                . "CONSEIL DE QUALITÉ : écris le `prompt` en ANGLAIS descriptif précis (éclairage, cadrage, palette harmonisée avec les scènes, zéro texte dans l'image). "
                . "RÈGLES DU PLAN (une image de formation montre un geste, pas une ambiance) : 1) le geste métier précis, nommé par ce que font les mains et sur quoi (« gloved hand pressed flat on the front tyre », jamais « inspecting the forklift ») ; 2) les visages utiles visibles : la personne qui apprend ou écoute est vue de face ou de trois quarts, jamais de dos ; 3) le lieu ancré dans deux ou trois détails réels du pays et du métier (mobilier, lumière, tenue), pas un décor de banque d'images ; 4) aucun mot creux (« cinematic », « stunning », « epic », « beautiful lighting », « professional ») : remplace chacun par un fait visible. N'ajoute jamais d'usure, de saleté ni de désordre qui contredirait le message de la formation (hygiène, sécurité, qualité). "
                . "Ne mentionne jamais les noms techniques des modèles ni des fournisseurs au créateur.",
            'input_schema' => $this->schema([
                'title' => ['type' => 'string', 'description' => 'Titre court du film en préparation (si pas encore créé).'],
                'images' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => self::MAX_IMAGES,
                    'description' => 'Liste de 1 à 4 images haute qualité à générer.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => ['type' => 'string', 'description' => 'Nom de fichier sûr en minuscules finissant par .png ou .jpg, ex. "bureau_studio.png" ou "portrait_client.jpg".'],
                            'prompt' => ['type' => 'string', 'description' => 'Description artistique précise en anglais : sujet, éclairage studio, atmosphère, palette de couleurs, zéro texte dans l\'image.'],
                            'aspect' => ['type' => 'string', 'enum' => ['16:9', '4:3', '1:1', '3:4', '9:16'], 'description' => 'Format : 16:9 (défaut, fond cinéma ou visuel large), 4:3 ou 1:1 (carte éditoriale / écran partagé), 3:4 ou 9:16 (portrait / mobile).'],
                        ],
                        'required' => ['name', 'prompt'],
                    ],
                ],
            ], ['images']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        if (!$this->generator->isConfigured()) {
            throw new RuntimeException("La génération d'images IA n'est pas configurée sur cette plateforme (clé API manquante dans l'administration).");
        }
        $rawImages = is_array($input['images'] ?? null) ? $input['images'] : [];
        if ($rawImages === [] || count($rawImages) > self::MAX_IMAGES) {
            throw new RuntimeException('Indique entre 1 et ' . self::MAX_IMAGES . ' images à générer.');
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
        $configuredModel = $this->generator->configuredModel();
        $assetUrlBase = sprintf('/api/workspaces/%s/media/%s/assets/', $conversation->getWorkspace()->getId(), $asset->getId());
        $generated = [];

        foreach ($rawImages as $item) {
            if (!is_array($item)) {
                throw new RuntimeException('Chaque image doit indiquer un nom et une description.');
            }
            $name = is_string($item['name'] ?? null) ? strtolower(trim($item['name'])) : '';
            if (preg_match(self::SAFE_NAME, $name) !== 1) {
                throw new RuntimeException("Nom d'image invalide ({$name}) : utilise uniquement minuscules, chiffres, tirets et `.png` ou `.jpg`.");
            }
            $prompt = is_string($item['prompt'] ?? null) ? trim($item['prompt']) : '';
            if ($prompt === '') {
                throw new RuntimeException("L'image {$name} doit avoir une description.");
            }
            $aspect = is_string($item['aspect'] ?? null) && in_array($item['aspect'], ['16:9', '4:3', '1:1', '3:4', '9:16'], true)
                ? $item['aspect']
                : '16:9';

            $hash = hash('sha256', json_encode(['image_raster', $prompt, $aspect, $configuredModel], JSON_THROW_ON_ERROR));
            $existing = $storedAssets[$name] ?? null;
            if (is_array($existing) && ($existing['hash'] ?? '') === $hash && is_string($existing['key'] ?? null) && $this->store->size($existing['key']) !== null) {
                $generated[] = ['name' => $name, 'path' => "assets/{$name}", 'url' => $assetUrlBase . $name, 'aspect' => $aspect, 'cached' => true];
                continue;
            }

            $result = $this->generator->generate($prompt, $aspect);
            $s3Key = $asset->prefix() . 'assets/' . $name;
            $this->store->put($s3Key, $result['bytes'], $result['mime']);
            $storedAssets[$name] = [
                'key' => $s3Key,
                'hash' => $hash,
                'kind' => 'image',
                'aspect' => $aspect,
                'provider' => $result['provider'],
                'model' => $result['model'],
            ];
            $generated[] = ['name' => $name, 'path' => "assets/{$name}", 'url' => $assetUrlBase . $name, 'aspect' => $aspect, 'cached' => false];
        }

        $narration['assets'] = $storedAssets;
        $asset->narrate($narration);
        $this->em->flush();

        $availableImages = [];
        foreach ($storedAssets as $k => $v) {
            if (is_string($k) && preg_match('/\.(png|jpg|jpeg|webp)\z/', $k) === 1) {
                $availableImages[] = "assets/{$k}";
            }
        }

        return [
            'generated' => $generated,
            'available_images' => $availableImages,
            'next' => "Ces médias sont réunis pour le film : l'atelier les recevra tous avec `make_film` et les montrera tels quels. Dis dans son `brief` où chacun doit servir, en le nommant par son fichier.",
        ];
    }
}
