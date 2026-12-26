<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaPlayback;
use Agent\Application\TrainingRequests;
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

    /** How a shot is asked for, still or moving: facts that can be seen, not a mood. */
    public const SHOT = "Écris `prompt` en anglais, en faits visibles : le geste précis, ce que font les mains et sur quoi (« gloved hand pressed flat on the front tyre », plutôt que « inspecting the forklift ») ; les visages utiles de face ou de trois quarts ; deux ou trois détails réels du pays et du métier (mobilier, lumière, tenue) ; le cadrage ; aucun texte dans l'image. "
        . "Des mots comme « cinematic », « stunning » ou « professional » ne décrivent rien : remplace-les par ce qu'on voit. "
        . "Rien ne doit contredire le message de la formation, comme un atelier sale pour une leçon d'hygiène.";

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
            'description' => "Crée jusqu'à 4 images sur mesure (photo, illustration, décor) pour le film en préparation dans ce fil : l'atelier les reçoit, les cadre et les anime. "
                . "Sers-t'en quand une scène gagne à montrer un lieu, un geste ou une personne. "
                . "Pour l'écran d'un logiciel ou d'un site, utilise capture_product_visual : une image générée inventerait l'interface. Pour un schéma, generate_visual. "
                . self::SHOT,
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
            ? mb_substr(trim($input['title']), 0, MakeFilmTool::TITLE_MAX)
            : 'Film animé';
        $asset = Studio2dProjects::ensure($this->em, $this->playback, $conversation->getWorkspace(), $user, $conversation, $title)['asset'];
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
