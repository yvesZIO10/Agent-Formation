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
    private const SAFE_NAME = '/\A[a-z0-9][a-z0-9_-]{0,40}\.png\z/';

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
            'description' => "Génère jusqu'à 6 visuels sur mesure (objets illustrés détaillés, produits métier, icônes 3D/vectorielles, personnages, éléments de décor) dans le STYLE EXACT demandé par le créateur, et les enregistre localement sous `assets/<nom>.png` pour les animer ensuite dans `draft_2d_video`. "
                . "RÈGLE ANTI-DIAPORAMA : génère par défaut des **éléments détourés sur fond transparent (`transparent: true`, `aspect: '1:1'` ou `'3:4'`)** que tu animeras individuellement en vrai motion design multi-calques (rebond élastique, inclinaison 3D, flottement avec ombre dynamique, connecteurs vectoriels, particules et UI vivante autour). "
                . "ÉVITE absolument de générer une seule grande photo opaque plein écran par scène (sinon la vidéo ressemble à un diaporama de photos fixes). "
                . "Utilise `reference` pour garder la cohérence visuelle (style, personnage ou produit) entre plusieurs visuels. "
                . "Ne mentionne jamais les noms techniques des moteurs d'image au créateur.",
            'input_schema' => $this->schema([
                'title' => ['type' => 'string', 'description' => 'Titre court de la vidéo en préparation (si pas encore créée).'],
                'visuals' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => self::MAX_VISUALS,
                    'description' => 'Liste ordonnée des éléments visuels détourés (ou visuels de scène) à générer selon le style exact du prompt utilisateur.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => ['type' => 'string', 'description' => 'Nom de fichier sûr en minuscules finissant par .png, ex. "bouclier_secu.png" ou "personnage_guide.png".'],
                            'prompt' => ['type' => 'string', 'description' => 'Description artistique précise fidèle au style demandé par le créateur (vectoriel flat, illustration éditoriale, 3D stylisée, aquarelle, papier découpé, photo studio, minimaliste…) : objet/sujet isolé centré, éclairage propre, zéro texte dans l\'image.'],
                            'aspect' => ['type' => 'string', 'enum' => ['1:1', '3:4', '16:9'], 'description' => 'Format : 1:1 (défaut) ou 3:4 pour un objet/personnage détouré animé ; 16:9 uniquement pour un plan d\'ambiance en arrière-plan combiné avec d\'autres calques animés.'],
                            'transparent' => ['type' => 'boolean', 'description' => 'true (défaut recommandé) pour un objet/personnage/illustration détouré sur fond transparent, prêt à être animé en vrai motion design multi-calques.'],
                            'reference' => ['type' => 'string', 'description' => 'Nom d\'un visuel déjà généré à utiliser comme référence de style ou de personnage.'],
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
                throw new RuntimeException("Nom de visuel invalide ({$name}) : utilise uniquement minuscules, chiffres, tirets et .png.");
            }
            $prompt = is_string($item['prompt'] ?? null) ? trim($item['prompt']) : '';
            if ($prompt === '') {
                throw new RuntimeException("Le visuel {$name} doit avoir une description.");
            }
            $aspect = is_string($item['aspect'] ?? null) && in_array($item['aspect'], ['16:9', '1:1', '3:4'], true) ? $item['aspect'] : '1:1';
            $transparent = array_key_exists('transparent', $item) ? ($item['transparent'] === true) : ($aspect !== '16:9');
            $refName = is_string($item['reference'] ?? null) ? strtolower(trim($item['reference'])) : '';
            $refBytes = null;
            if ($refName !== '') {
                if (isset($bytesCache[$refName])) {
                    $refBytes = $bytesCache[$refName];
                } elseif (isset($storedAssets[$refName]['key']) && is_string($storedAssets[$refName]['key'])) {
                    $refBytes = $this->store->read($storedAssets[$refName]['key']);
                }
            }

            $hash = hash('sha256', json_encode([$prompt, $aspect, $transparent, $refName], JSON_THROW_ON_ERROR));
            $existing = $storedAssets[$name] ?? null;
            if (is_array($existing) && ($existing['hash'] ?? '') === $hash && is_string($existing['key'] ?? null) && $this->store->size($existing['key']) !== null) {
                $generated[] = ['name' => $name, 'path' => "assets/{$name}", 'cached' => true];
                continue;
            }

            $result = $this->generator->generate($prompt, $aspect, $transparent, $refBytes);
            $s3Key = $asset->prefix() . 'assets/' . $name;
            $this->store->put($s3Key, $result['bytes'], $result['mime']);
            $bytesCache[$name] = $result['bytes'];
            $storedAssets[$name] = [
                'key' => $s3Key,
                'hash' => $hash,
                'aspect' => $aspect,
                'transparent' => $transparent,
                'provider' => $result['provider'],
                'model' => $result['model'],
            ];
            $generated[] = ['name' => $name, 'path' => "assets/{$name}", 'cached' => false, 'transparent' => $transparent];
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
