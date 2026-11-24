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
 * Generates custom AI illustrations, Pixar-style 3D characters, studio backgrounds, or vector-style art
 * (via OpenRouter or OpenAI gpt-image-1) and stores them privately in MinIO so `draft_2d_video` can
 * reference them locally as `assets/<name>.png` with 2.5D parallax motion and crisp HTML typography.
 */
final class GenerateSceneVisualsTool extends TrainingTool
{
    public const MAX_VISUALS = 6;
    private const SAFE_NAME = '/\A[a-z0-9][a-z0-9_-]{0,40}\.(svg|png)\z/';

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
        return 'generate_scene_visuals';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Génère jusqu'à 6 visuels sur mesure dans le STYLE EXACT demandé par le créateur, et les enregistre localement sous `assets/<nom>.svg` (ou `.png`) pour les animer ensuite dans `draft_2d_video`. "
                . "VECTEUR SVG NATIF RECOMMANDÉ PAR DÉFAUT (`kind: 'vector'`, fichier `.svg`) : produit de vrais vecteurs SVG ultra-nets, sans AUCUN halo noir ni bord carré, parfaits pour des animations 2D propres et maîtrisées (icônes illustrées, personnages 2D, objets métier, schémas, mascottes). "
                . "Utilise `kind: 'raster'` (`.png`) uniquement si le créateur demande explicitement un rendu photoréaliste, peinture ou 3D texturée. "
                . "RÈGLE ANTI-CONTAMINATION : n'utilise JAMAIS `reference` d'un objet vers un autre objet différent (par exemple ne passe jamais une enveloppe en référence pour un bouclier ou un personnage !) ; réserve `reference` uniquement au MÊME personnage dans une autre pose. "
                . "RÈGLE ANTI-DIAPORAMA : privilégie des éléments isolés animés en vrai motion design multi-calques, pas une grande photo fixe par scène. "
                . "Ne mentionne jamais les noms techniques des moteurs d'image au créateur.",
            'input_schema' => $this->schema([
                'title' => ['type' => 'string', 'description' => 'Titre court de la vidéo en préparation (si pas encore créée).'],
                'visuals' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => self::MAX_VISUALS,
                    'description' => 'Liste ordonnée des visuels vectoriels SVG (recommandé) ou PNG à générer selon le style exact du prompt utilisateur.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => ['type' => 'string', 'description' => 'Nom de fichier sûr en minuscules finissant par .svg (recommandé pour le vectoriel) ou .png, ex. "bouclier_secu.svg" ou "personnage_guide.svg".'],
                            'kind' => ['type' => 'string', 'enum' => ['vector_pro', 'vector', 'raster_pro', 'raster'], 'description' => 'vector_pro (défaut recommandé : SVG vectoriel haute précision pour personnages 2D, illustrations riches et objets détaillés), vector (SVG épuré rapide pour icônes et symboles simples), raster_pro (illustration texturée/photo studio haute qualité), raster (PNG détouré transparent si nécessaire).'],
                            'prompt' => ['type' => 'string', 'description' => 'Description artistique précise fidèle au style demandé par le créateur : objet/sujet isolé centré, palette harmonisée avec la scène, zéro texte dans l\'image.'],
                            'aspect' => ['type' => 'string', 'enum' => ['1:1', '3:4', '16:9'], 'description' => 'Format : 1:1 (défaut) ou 3:4 pour un objet/personnage animé ; 16:9 pour un décor vectoriel combiné avec d\'autres calques animés.'],
                            'transparent' => ['type' => 'boolean', 'description' => 'true (défaut) pour retirer le fond et animer l\'objet librement en multi-calques.'],
                            'reference' => ['type' => 'string', 'description' => 'Uniquement pour le MÊME personnage dans une autre pose (mode raster) : ne JAMAIS passer un objet différent en référence.'],
                        ],
                        'required' => ['name', 'prompt'],
                    ],
                ],
            ], ['visuals']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        if (!$this->generator->isConfigured()) {
            throw new RuntimeException("La génération de visuels n'est pas configurée sur cette plateforme.");
        }
        $rawVisuals = is_array($input['visuals'] ?? null) ? $input['visuals'] : [];
        if ($rawVisuals === [] || count($rawVisuals) > self::MAX_VISUALS) {
            throw new RuntimeException('Indique entre 1 et ' . self::MAX_VISUALS . ' visuels à générer.');
        }

        $title = is_string($input['title'] ?? null) && trim($input['title']) !== '' ? mb_substr(trim($input['title']), 0, Draft2dVideoTool::TITLE_MAX) : 'Leçon animée';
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
        $bytesCache = [];
        $generated = [];

        foreach ($rawVisuals as $item) {
            if (!is_array($item)) {
                throw new RuntimeException('Chaque visuel doit indiquer un nom et une description.');
            }
            $name = is_string($item['name'] ?? null) ? strtolower(trim($item['name'])) : '';
            if (preg_match(self::SAFE_NAME, $name) !== 1) {
                throw new RuntimeException("Nom de visuel invalide ({$name}) : utilise uniquement minuscules, chiffres, tirets et .svg ou .png.");
            }
            $prompt = is_string($item['prompt'] ?? null) ? trim($item['prompt']) : '';
            if ($prompt === '') {
                throw new RuntimeException("Le visuel {$name} doit avoir une description.");
            }
            $kind = is_string($item['kind'] ?? null) && in_array($item['kind'], ['vector_pro', 'vector', 'raster_pro', 'raster'], true)
                ? $item['kind']
                : (str_ends_with($name, '.svg') || $this->generator->supportsVector() ? 'vector_pro' : 'raster');
            $aspect = is_string($item['aspect'] ?? null) && in_array($item['aspect'], ['1:1', '3:4', '16:9'], true) ? $item['aspect'] : '1:1';
            $transparent = array_key_exists('transparent', $item) ? ($item['transparent'] === true) : ($aspect !== '16:9');
            $refName = in_array($kind, ['raster', 'raster_pro'], true) && is_string($item['reference'] ?? null) ? strtolower(trim($item['reference'])) : '';
            $refBytes = null;
            if ($refName !== '') {
                if (isset($bytesCache[$refName])) {
                    $refBytes = $bytesCache[$refName];
                } elseif (isset($storedAssets[$refName]['key']) && is_string($storedAssets[$refName]['key'])) {
                    $refBytes = $this->store->read($storedAssets[$refName]['key']);
                }
            }

            $hash = hash('sha256', json_encode([$prompt, $aspect, $transparent, $refName, $kind], JSON_THROW_ON_ERROR));
            $existing = $storedAssets[$name] ?? null;
            if (is_array($existing) && ($existing['hash'] ?? '') === $hash && is_string($existing['key'] ?? null) && $this->store->size($existing['key']) !== null) {
                $generated[] = ['name' => $name, 'path' => "assets/{$name}", 'cached' => true, 'kind' => $kind];
                continue;
            }

            $result = $this->generator->generate($prompt, $aspect, $transparent, $refBytes, null, $kind);
            // Align file extension with actual returned MIME (e.g. .svg when Recraft returns SVG)
            $actualExt = $result['ext'];
            $finalName = preg_replace('/\.(svg|png)\z/', '.' . $actualExt, $name) ?? $name;
            $s3Key = $asset->prefix() . 'assets/' . $finalName;
            $this->store->put($s3Key, $result['bytes'], $result['mime']);
            $bytesCache[$finalName] = $result['bytes'];
            $storedAssets[$finalName] = [
                'key' => $s3Key,
                'hash' => $hash,
                'aspect' => $aspect,
                'transparent' => $transparent,
                'kind' => $actualExt === 'svg' ? 'vector' : 'raster',
                'provider' => $result['provider'],
                'model' => $result['model'],
            ];
            $generated[] = ['name' => $finalName, 'path' => "assets/{$finalName}", 'cached' => false, 'kind' => $actualExt === 'svg' ? 'vector' : 'raster', 'transparent' => $transparent];
        }

        $narration['assets'] = $storedAssets;
        $asset->narrate($narration);
        $this->em->flush();

        $available = array_map(static fn(string $n): string => "assets/{$n}", array_keys($storedAssets));

        return [
            'generated' => $generated,
            'available_assets' => $available,
            'next' => 'Tes visuels sont prêts dans `assets/`. Appelle maintenant `draft_2d_video` en les affichant avec `<img src="assets/...">` et en les animant en parallaxe 2.5D (zoom lent Ken Burns sur le décor + mouvement indépendant du personnage/objet + titres et éléments UI nets par-dessus, sans aucun chevauchement).',
        ];
    }
}
