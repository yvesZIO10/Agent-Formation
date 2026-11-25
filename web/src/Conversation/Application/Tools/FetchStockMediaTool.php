<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaPlayback;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Agent\Infrastructure\MediaStore;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Fetches up to 48 real royalty-free curated photographs (Unsplash/Lorem Picsum editorial IDs) in parallel
 * and/or imports conversation-uploaded images into `assets/` so `draft_2d_video` can use real photography
 * offline inside Chromium (collages, 16th-note photo flashes, 3x3 moodboards, 120-image logo bursts).
 */
final class FetchStockMediaTool extends TrainingTool
{
    public const MAX_PHOTOS = 48;

    /** Curated diverse editorial photography IDs (architecture, studio objects, nature, portraits, minimal scenes). */
    private const CURATED_IDS = [
        10, 11, 13, 14, 15, 16, 17, 18, 19, 20,
        21, 22, 24, 25, 26, 27, 28, 29, 30, 31,
        33, 35, 36, 37, 39, 40, 42, 43, 44, 48,
        49, 50, 54, 56, 57, 58, 60, 62, 63, 64,
        65, 66, 68, 70, 74, 76, 77, 78, 82, 84,
        88, 91, 96, 100, 102, 103, 104, 106, 108, 110,
    ];

    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private MediaPlayback $playback,
        private MediaStore $store,
        private EntityManagerInterface $em,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'fetch_stock_media';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Télécharge en parallèle jusqu\'à 48 vraies photographies éditoriales libres de droits haute résolution (`assets/photo_01.jpg` … `assets/photo_48.jpg`) et les stocke localement pour les utiliser hors ligne dans `draft_2d_video` (collages, rafales en doubles-croches, moodboards 3×3, nuages de 120 images, washes floutés derrière du verre liquide). '
                . 'Utilise cet outil dès qu\'un brief demande une banque de photos réelles (10 à 48+ images) au lieu de répéter seulement 4 ou 8 visuels.',
            'input_schema' => $this->schema([
                'title' => ['type' => 'string', 'description' => 'Titre du film (si pas encore créé).'],
                'count' => ['type' => 'integer', 'minimum' => 4, 'maximum' => self::MAX_PHOTOS, 'description' => 'Nombre de photographies réelles à récupérer (ex. 24 ou 48).'],
                'aspect' => ['type' => 'string', 'enum' => ['1:1', '16:9', '9:16'], 'description' => 'Format des photos : 1:1 (défaut, 900×900), 16:9 (1280×720) ou 9:16 (720×1280).'],
                'seed_offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 50, 'description' => 'Décalage optionnel dans la sélection éditoriale (défaut 0).'],
            ], ['count']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $count = max(4, min(self::MAX_PHOTOS, (int) ($input['count'] ?? 24)));
        $aspect = is_string($input['aspect'] ?? null) && in_array($input['aspect'], ['1:1', '16:9', '9:16'], true)
            ? $input['aspect']
            : '1:1';
        [$w, $h] = match ($aspect) {
            '16:9' => [1280, 720],
            '9:16' => [720, 1280],
            default => [900, 900],
        };
        $offset = max(0, (int) ($input['seed_offset'] ?? 0));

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

        $pool = self::CURATED_IDS;
        $poolLen = count($pool);
        $candidates = [];
        for ($i = 0; $i < min($poolLen, $count + 12); $i++) {
            $candidates[] = $pool[($offset + $i) % $poolLen];
        }

        // Parallel cURL multi-handle download in batches of 12 (fast ~3-5s for 48 photos!)
        $downloaded = [];
        foreach (array_chunk($candidates, 12) as $batch) {
            if (count($downloaded) >= $count) {
                break;
            }
            $mh = curl_multi_init();
            $handles = [];
            foreach ($batch as $pid) {
                $ch = curl_init(sprintf('https://picsum.photos/id/%d/%d/%d', $pid, $w, $h));
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS => 4,
                    CURLOPT_TIMEOUT => 18,
                    CURLOPT_CONNECTTIMEOUT => 8,
                    CURLOPT_USERAGENT => 'AgentFormationStudio/1.0',
                ]);
                curl_multi_add_handle($mh, $ch);
                $handles[$pid] = $ch;
            }
            do {
                $status = curl_multi_exec($mh, $active);
                if ($active) {
                    curl_multi_select($mh, 0.5);
                }
            } while ($active && $status === CURLM_OK);

            foreach ($handles as $pid => $ch) {
                $bytes = curl_multi_getcontent($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                if (count($downloaded) >= $count) {
                    continue;
                }
                if ($code === 200 && is_string($bytes) && strlen($bytes) > 5000 && str_starts_with($bytes, "\xFF\xD8")) {
                    $downloaded[] = ['pid' => $pid, 'bytes' => $bytes];
                }
            }
            curl_multi_close($mh);
        }

        if ($downloaded === []) {
            throw new RuntimeException('Impossible de récupérer des photographies libres de droits pour le moment.');
        }

        $ready = [];
        foreach ($downloaded as $idx => $item) {
            $name = sprintf('photo_%02d.jpg', $idx + 1);
            $s3Key = $asset->prefix() . 'assets/' . $name;
            $this->store->put($s3Key, $item['bytes'], 'image/jpeg');
            $storedAssets[$name] = [
                'key' => $s3Key,
                'hash' => hash('sha256', $item['bytes']),
                'kind' => 'image',
                'aspect' => $aspect,
                'source' => 'stock_curated',
            ];
            $ready[] = "assets/{$name}";
        }

        $narration['assets'] = $storedAssets;
        $asset->narrate($narration);
        $this->em->flush();

        return [
            'fetched' => count($ready),
            'aspect' => $aspect,
            'size' => "{$w}x{$h}",
            'sample_url' => $assetUrlBase . 'photo_01.jpg',
            'assets' => $ready,
            'next' => sprintf(
                '%d vraies photographies sont prêtes dans `assets/photo_01.jpg` … `assets/photo_%02d.jpg`. Charge-les dans `draft_2d_video` avec `new Image()` en attendant `window.READY`, et pré-calcule tes miniatures arrondies / washes floutés UNE SEULE FOIS au démarrage (dans `window.READY`) pour un rendu 60 i/s ultra-rapide.',
                count($ready),
                count($ready),
            ),
        ];
    }
}
